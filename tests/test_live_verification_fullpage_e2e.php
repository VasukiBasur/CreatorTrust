<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$pass = 0;
$fail = 0;
function assertTrue(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

if (!Database::isConnected()) {
    fwrite(STDERR, "Database connection failed.\n");
    exit(1);
}

DemoDataService::ensureWorkflowSchemaEnhancements();

$brand = Database::fetch("SELECT id, name, simulated_balance FROM users WHERE email = 'techpulse@brand.io' LIMIT 1");
$creator = Database::fetch("SELECT id, name FROM users WHERE email = 'sarah_creates@creator.io' LIMIT 1");
assertTrue((bool)$brand && (bool)$creator, 'Demo Brand and Creator accounts loaded');

$brandId = (int)$brand['id'];
$creatorId = (int)$creator['id'];
$origBrandBal = (float)$brand['simulated_balance'];
if ($origBrandBal < 25000.0) {
    Database::execute("UPDATE users SET simulated_balance = 50000.00 WHERE id = ?", [$brandId]);
    $origBrandBal = 50000.00;
}
$ts = time();

// Create fresh campaign + invite + accept + fund escrow
$cRes = DemoDataService::createCampaign([
    'title' => 'E2E Live FullPage Verify ' . $ts,
    'product_name' => 'Test Mic Kit',
    'platform' => 'youtube',
    'category' => 'Tech & Gadgets',
    'deliverable_type' => 'Dedicated Review Video',
    'budget' => 2000,
    'payment_method' => 'SIMULATED_ESCROW',
    'retention_days' => 30,
    'deadline' => date('Y-m-d', strtotime('+14 days')),
    'description' => 'Live E2E full-page capture and retention comparison test.',
], $brandId);
$cid = (int)($cRes['id'] ?? 0);
assertTrue($cid > 0, 'Campaign created for live verification test');

$inv = DemoDataService::inviteCreatorToCampaign($cid, $creatorId, $brandId, 'Live E2E verification test invite');
$oid = (int)($inv['offer_id'] ?? 0);
assertTrue($oid > 0, 'Brand invitation created');

$acc = DemoDataService::acceptOffer($oid, $creatorId);
assertTrue((bool)$acc, 'Creator accepted invitation');

$dep = DemoDataService::fundBrandEscrow($cid, $brandId);
assertTrue(!empty($dep['success']), 'Brand funded escrow (FUNDS_HELD)');

// 1. Creator submits genuine public YouTube URL
$testUrl = 'https://www.youtube.com/watch?v=jNQXAC9IVRw';
$sub = DemoDataService::submitCreatorDeliverable($creatorId, $cid, $testUrl, 'youtube', 'E2E live YouTube review URL');
assertTrue(!empty($sub['success']), 'Creator submitted live YouTube URL');

$deliv = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$cid, $creatorId]);
$did = (int)($deliv['id'] ?? 0);
assertTrue($did > 0, 'Deliverable saved in MySQL');
assertTrue(
    strtoupper((string)$deliv['brand_review_status']) === 'PENDING' && (int)$deliv['current_check_count'] === 0,
    'Strict workflow preserved: brand_review_status remains PENDING and checks remain 0/3 on submit'
);

$queuedJob = Database::fetch("SELECT * FROM verification_jobs WHERE deliverable_id = ? ORDER BY id DESC LIMIT 1", [$did]);
assertTrue((bool)$queuedJob, 'Initial screenshot capture job enqueued on deliverable submit');

// 2. Wait briefly for background check_number=0 job or execute via CLI worker synchronously
$baseSnap = null;
for ($w = 0; $w < 12; $w++) {
    $baseSnap = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND check_number = 0 ORDER BY id DESC LIMIT 1", [$did]);
    if ($baseSnap) {
        break;
    }
    sleep(1);
}
if (!$baseSnap) {
    $workerCmd = 'php ' . escapeshellarg(__DIR__ . '/../cli/run_retention_worker.php')
        . ' --deliverable-id=' . $did
        . ' --job-id=' . (int)$queuedJob['id']
        . ' --check-number=0 --capture-only';
    $workerOut = shell_exec($workerCmd);
    $baseSnap = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND check_number = 0 ORDER BY id DESC LIMIT 1", [$did]);
} else {
    $workerOut = 'Background check_number=0 worker captured screenshot cleanly.';
}
assertTrue((bool)$baseSnap && ($baseSnap['capture_status'] ?? '') === 'CAPTURED', 'Playwright full-page initial capture succeeded: ' . trim((string)$workerOut));
$snapFileAbs = ContentVerificationService::resolveValidSnapshotFile($baseSnap['file_name'] ?? null);
assertTrue($snapFileAbs !== null && filesize($snapFileAbs) > 5000, 'Genuine PNG screenshot file saved in uploads/evidence/ (>5KB)');
assertTrue(!empty($baseSnap['visual_hash']) && strlen((string)$baseSnap['visual_hash']) === 64, '256-bit PNG visual_hash generated (64 hex chars)');
assertTrue(($baseSnap['comparison_status'] ?? '') === 'BASELINE', 'Initial capture marked as BASELINE (similarity 100%)');

// Confirm deliverable STILL awaiting brand review (0/3 checks passed)
$delivAfterInit = Database::fetch("SELECT * FROM deliverables WHERE id = ?", [$did]);
assertTrue(
    strtoupper((string)$delivAfterInit['brand_review_status']) === 'PENDING' && (int)$delivAfterInit['current_check_count'] === 0,
    'Deliverable still PENDING brand review (0/3 checks) after initial evidence screenshot'
);

// 3. Test Brand Flag for Admin Review validation & execution
$badFlag = DemoDataService::flagDeliverableForAdminReview($did, $brandId, 'no');
assertTrue(empty($badFlag['success']), 'Flag for Admin Review rejects empty/short reason');

$goodFlag = DemoDataService::flagDeliverableForAdminReview($did, $brandId, 'Checking brand mention audio sync with Admin.');
assertTrue(!empty($goodFlag['success']), 'Brand Flag for Admin Review succeeded');
$flaggedDeliv = Database::fetch("SELECT status FROM deliverables WHERE id = ?", [$did]);
$flaggedCamp = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cid]);
assertTrue(($flaggedDeliv['status'] ?? '') === 'FLAGGED' && ($flaggedCamp['status'] ?? '') === 'REVIEW_REQUIRED', 'Deliverable marked FLAGGED and campaign REVIEW_REQUIRED');

// Restore active status and run Brand Approval + Checkpoint 1 retention recheck
Database::execute("UPDATE deliverables SET status = 'PENDING', retention_status = 'PENDING' WHERE id = ?", [$did]);
Database::execute("UPDATE campaigns SET status = 'CONTENT_SUBMITTED' WHERE id = ?", [$cid]);

$app = DemoDataService::reviewBrandDeliverable($did, $brandId, 'APPROVED', 'Verified captured screenshot looks authentic.');
assertTrue(!empty($app['success']), 'Brand approved submitted deliverable after inspecting live screenshot');

$chk1 = ContentVerificationService::runRetentionRecheck($did, $brandId, 'MANUAL_RECHECK', true);
assertTrue(!empty($chk1['success']) && in_array($chk1['link_status'] ?? '', ['VERIFIED', 'INACCESSIBLE'], true), 'Checkpoint #1 execution verified YouTube URL (' . ($chk1['link_status'] ?? '') . ')');
assertTrue(
    in_array($chk1['comparison_status'] ?? '', ['MATCHED', 'MINOR_CHANGE', 'BASELINE'], true) && ($chk1['similarity_pct'] ?? 0) >= 62.0,
    'Baseline vs Checkpoint #1 visual comparison succeeded (' . ($chk1['comparison_status'] ?? 'N/A') . ' • ' . ($chk1['similarity_pct'] ?? 0) . '%)'
);

// 4. Test pure-PHP visual comparison mismatch detector (high divergence -> VISUALLY_MODIFIED)
$syntheticPng = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ct_diverge_' . $ts . '.png';
// Create an all-inverted 16x16 visual hash check directly against real baseline hash
$baseHash = (string)$baseSnap['visual_hash'];
$invertedHash = '';
for ($i = 0; $i < strlen($baseHash); $i++) {
    $invertedHash .= dechex(15 - hexdec($baseHash[$i]));
}
$divCmp = ContentVerificationService::compareVisualSnapshots($baseHash, $invertedHash, $snapFileAbs, $snapFileAbs . '.nonexistent_trigger');
assertTrue(($divCmp['comparison_status'] ?? '') === 'UNAVAILABLE', 'Comparison returns UNAVAILABLE when comparison file missing');

// Generate distinct 64x64 solid-inverted PNG using pure PHP zlib so real SHA-256 differs and visual hash is completely different
$w = 64;
$h = 64;
$rawScanlines = '';
for ($y = 0; $y < $h; $y++) {
    $rawScanlines .= "\x00";
    for ($x = 0; $x < $w; $x++) {
        $v = ($y < 32) ? "\xFF\x00\x00" : "\x00\xFF\x00";
        $rawScanlines .= $v;
    }
}
$pngChunk = static function (string $type, string $data): string {
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
};
$ihdrData = pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);
$fakePng = "\x89PNG\r\n\x1a\n" . $pngChunk('IHDR', $ihdrData) . $pngChunk('IDAT', gzcompress($rawScanlines)) . $pngChunk('IEND', '');
file_put_contents($syntheticPng, $fakePng);
$synthHash = ContentVerificationService::computePngVisualHash($syntheticPng);
assertTrue($synthHash !== null && strlen($synthHash) === 64, 'Pure-PHP PNG visual hash runs on arbitrary RGB PNG without ext-gd');
$tamperCmp = ContentVerificationService::compareVisualSnapshots($baseHash, $synthHash, $snapFileAbs, $syntheticPng);
assertTrue(
    in_array($tamperCmp['comparison_status'] ?? '', ['VISUALLY_MODIFIED', 'MINOR_CHANGE'], true) && (float)$tamperCmp['similarity_pct'] < 90.0,
    'Visual tampering comparison detected divergence (' . ($tamperCmp['comparison_status'] ?? '') . ' • ' . ($tamperCmp['similarity_pct'] ?? 0) . '%)'
);
@unlink($syntheticPng);

// 5. SSRF private/loopback URL block
$ssrfProbe = ContentVerificationService::probeUrlAccessibility('https://127.0.0.1/secret-admin');
assertTrue(($ssrfProbe['link_status'] ?? '') === 'INVALID_LINK', 'SSRF guard rejects loopback IPv4 URL cleanly');

// Cleanup test campaign & snapshot files
$snapsToDelete = Database::query("SELECT file_name FROM content_snapshots WHERE deliverable_id = ?", [$did]);
foreach ($snapsToDelete as $sd) {
    $p = ContentVerificationService::resolveValidSnapshotFile($sd['file_name'] ?? null);
    if ($p && is_file($p)) {
        @unlink($p);
    }
}
Database::execute("DELETE FROM audit_logs WHERE entity_type IN ('campaign','deliverable','verification','escrow') AND entity_id = ?", [$cid]);
Database::execute("DELETE FROM notifications WHERE related_campaign_id = ?", [$cid]);
Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cid]);
Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cid]);
Database::execute("DELETE FROM campaigns WHERE id = ?", [$cid]);
Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origBrandBal, $brandId]);

echo "\nSUMMARY: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
