<?php
/**
 * CreatorTrust — 3-Stage Playwright Screenshot Capture, Security & Comparison E2E Suite
 * Tests real Playwright captures for Initial Snapshot, 12-Hour Snapshot, 24-Hour Snapshot,
 * deduplication, missing-file guard, and Admin evidence endpoint security.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$pass = 0;
$fail = 0;
function snapCheck(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

function snapHttp(string $url, ?string $cookieFile = null, ?array $post = null, bool $follow = false): array {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => $follow,
    ];
    if ($cookieFile) {
        $opts[CURLOPT_COOKIEJAR] = $cookieFile;
        $opts[CURLOPT_COOKIEFILE] = $cookieFile;
    }
    if ($post !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [
        'code' => $code,
        'headers' => substr((string)$raw, 0, $hSize),
        'body' => substr((string)$raw, $hSize),
    ];
}

$pdo = Database::getConnection();
if (!$pdo) {
    fwrite(STDERR, "MySQL required.\n");
    exit(1);
}

$brand = Database::fetch("SELECT id, simulated_balance FROM users WHERE email = 'techpulse@brand.io' LIMIT 1");
$creator = Database::fetch("SELECT id, simulated_balance FROM users WHERE email = 'sarah_creates@creator.io' LIMIT 1");
$admin = Database::fetch("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
if (!$brand || !$creator || !$admin) {
    fwrite(STDERR, "Seed users missing.\n");
    exit(1);
}

$origBrandBal = (float)$brand['simulated_balance'];
$origCreatorBal = (float)$creator['simulated_balance'];
$createdCid = 0;
$failedCid = 0;
$capturedFiles = [];
$adminCookie = tempnam(sys_get_temp_dir(), 'adm_ck_');
$brandCookie = tempnam(sys_get_temp_dir(), 'brd_ck_');

try {
    echo "=== 1. Deliverable Submit -> Checkpoint 1 (Initial Snapshot) via Real Playwright ===\n";
    $camp = DemoDataService::createCampaign([
        'title' => 'E2E 3-Stage Snapshots ' . time(),
        'description' => 'Testing real Playwright Initial, 12-Hour, and 24-Hour captures.',
        'budget' => 12000,
        'platform' => 'youtube',
        'category' => 'Tech',
        'creator_id' => (int)$creator['id'],
    ], (int)$brand['id']);
    $createdCid = (int)($camp['id'] ?? 0);
    snapCheck('Campaign created', $createdCid > 0, "cid={$createdCid}");

    $url = 'https://www.youtube.com/watch?v=aqWaHVynmcQ';
    DemoDataService::submitDeliverable($createdCid, $url, (int)$creator['id'], 'youtube');
    $deliv = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? LIMIT 1", [$createdCid]);
    $did = (int)($deliv['id'] ?? 0);
    snapCheck('Deliverable submitted & initial link check VERIFIED', $did > 0 && ($deliv['link_status'] ?? '') === 'VERIFIED');

    // Wait briefly (up to 18s) for async Checkpoint 1 background job launched by submitDeliverable() to complete, or run fallback worker if still queued
    $snap1 = null;
    for ($w = 0; $w < 18; $w++) {
        $snap1 = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND check_number = 1 ORDER BY id DESC LIMIT 1", [$did]);
        if ($snap1) break;
        sleep(1);
    }
    if (!$snap1) {
        ContentVerificationService::runScheduledWorker(false, $did);
        $snap1 = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND check_number = 1 ORDER BY id DESC LIMIT 1", [$did]);
    }
    $file1Ok = $snap1 && ($snap1['capture_status'] ?? '') === 'CAPTURED' && ContentVerificationService::resolveValidSnapshotFile($snap1['file_name'] ?? null) !== null;
    if ($snap1 && !empty($snap1['file_name'])) {
        $capturedFiles[] = $snap1['file_name'];
    }
    snapCheck('Checkpoint 1 (Initial Snapshot) captured real PNG file & labeled Initial Snapshot', $file1Ok && ($snap1['checkpoint_label'] ?? '') === 'Initial Snapshot', $snap1['file_name'] ?? 'none');

    // Duplicate prevention check for Checkpoint 1
    $dup1 = ContentVerificationService::capturePageScreenshot($createdCid, $did, (int)$creator['id'], $url, 1, 'Initial Snapshot', 'dup_guard_c1', (int)($snap1['verification_log_id'] ?? 0), 200);
    $cntAfterDup = (int)(Database::fetch("SELECT COUNT(*) AS c FROM content_snapshots WHERE deliverable_id = ? AND check_number = 1 AND capture_status = 'CAPTURED'", [$did])['c'] ?? 0);
    snapCheck('Checkpoint 1 deduplication prevents overwriting/duplicating screenshot', !empty($dup1['duplicate']) && $cntAfterDup === 1);

    echo "\n=== 2. Automated 12-Hour & 24-Hour Checkpoints via Retention Worker ===\n";
    // Simulate 12-hour schedule becoming due
    Database::execute("UPDATE verification_logs SET scheduled_at = DATE_SUB(NOW(), INTERVAL 5 MINUTE) WHERE deliverable_id = ? AND check_number = 2", [$did]);
    $w2 = ContentVerificationService::runScheduledWorker(false, $did);
    $snap2 = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND check_number = 2 ORDER BY id DESC LIMIT 1", [$did]);
    $file2Ok = $snap2 && ($snap2['capture_status'] ?? '') === 'CAPTURED' && ContentVerificationService::resolveValidSnapshotFile($snap2['file_name'] ?? null) !== null;
    if ($snap2 && !empty($snap2['file_name'])) {
        $capturedFiles[] = $snap2['file_name'];
    }
    snapCheck('Checkpoint 2 (12-Hour Snapshot) captured separate PNG & preserved Checkpoint 1', $file2Ok && ($snap2['checkpoint_label'] ?? '') === '12-Hour Snapshot' && ($snap2['file_name'] ?? '') !== ($snap1['file_name'] ?? ''), $snap2['file_name'] ?? 'none');

    // Simulate 24-hour schedule becoming due
    Database::execute("UPDATE verification_logs SET scheduled_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE deliverable_id = ? AND check_number = 3", [$did]);
    $w3 = ContentVerificationService::runScheduledWorker(false, $did);
    $snap3 = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND check_number = 3 ORDER BY id DESC LIMIT 1", [$did]);
    $file3Ok = $snap3 && ($snap3['capture_status'] ?? '') === 'CAPTURED' && ContentVerificationService::resolveValidSnapshotFile($snap3['file_name'] ?? null) !== null;
    if ($snap3 && !empty($snap3['file_name'])) {
        $capturedFiles[] = $snap3['file_name'];
    }
    snapCheck('Checkpoint 3 (24-Hour Snapshot) captured separate PNG & completed 3/3 retention', $file3Ok && ($snap3['checkpoint_label'] ?? '') === '24-Hour Snapshot' && ($snap3['file_name'] ?? '') !== ($snap2['file_name'] ?? ''), $snap3['file_name'] ?? 'none');

    // Re-running worker adds ZERO duplicate captures
    $wDup = ContentVerificationService::runScheduledWorker(true, $did);
    $totalSnaps = (int)(Database::fetch("SELECT COUNT(*) AS c FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED'", [$did])['c'] ?? 0);
    snapCheck('All 3 checkpoints stored separately without overwriting or duplicating', $totalSnaps === 3, "count={$totalSnaps}");

    echo "\n=== 3. Three-Stage History, Comparison & Missing-File Guard ===\n";
    $vLogs = DemoDataService::getVerificationLogs($createdCid);
    $snapOv = ContentVerificationService::getContentSnapshotsOverview(null, null, BASE_URL);
    $campSnaps = array_values(array_filter($snapOv['all_snapshots'] ?? [], fn($s) => (int)($s['campaign_id'] ?? 0) === $createdCid));
    $threeStage = ContentVerificationService::getThreeStageDeliverableDetails($did, $vLogs, $campSnaps);

    snapCheck(
        '3-stage API returns Initial, 12-Hour, and 24-Hour stages all completed with comparison active',
        count($threeStage['stages']) === 3
        && $threeStage['stages'][0]['checkpoint_completed'] === true
        && $threeStage['stages'][1]['checkpoint_completed'] === true
        && $threeStage['stages'][2]['checkpoint_completed'] === true
        && $threeStage['comparison']['overall_status'] === 'RETAINED_ALL_3'
        && $threeStage['comparison']['can_compare_side_by_side'] === true
    );

    // Ensure private OS file paths are NOT leaked in JSON snapshots
    $jsonDump = (string)json_encode($threeStage, JSON_UNESCAPED_SLASHES);
    $hasWinPath = (bool)preg_match('/[A-Za-z]:\\\\/', $jsonDump);
    $hasEvidenceDir = str_contains($jsonDump, 'uploads/evidence');
    snapCheck('No server filesystem paths exposed in 3-stage payload', !$hasWinPath && !$hasEvidenceDir, $hasWinPath || $hasEvidenceDir ? 'Matched leaked path' : '');

    // Missing file guard: delete Checkpoint 3 file temporarily & confirm CAPTURED is NOT fabricated
    $missingFn = (string)($snap3['file_name'] ?? '');
    if ($missingFn !== '' && is_file(__DIR__ . '/../uploads/evidence/' . $missingFn)) {
        $bak = file_get_contents(__DIR__ . '/../uploads/evidence/' . $missingFn);
        @unlink(__DIR__ . '/../uploads/evidence/' . $missingFn);
        $lvCheck = array_values(array_filter(ContentVerificationService::getLinkVerifications(null, null), fn($r) => (int)$r['deliverable_id'] === $did));
        $snapOvMissing = ContentVerificationService::getContentSnapshotsOverview(null, null, BASE_URL);
        $missingSnapEntry = array_values(array_filter($snapOvMissing['all_snapshots'] ?? [], fn($s) => (int)$s['record_id'] === (int)$snap3['id']));
        snapCheck(
            'Missing screenshot file never shows CAPTURED (downgraded to CAPTURE_UNAVAILABLE cleanly)',
            !empty($missingSnapEntry) && $missingSnapEntry[0]['capture_status'] === 'CAPTURE_UNAVAILABLE' && empty($missingSnapEntry[0]['image_url'])
        );
        // Restore Checkpoint 3 file for HTTP test & verification
        file_put_contents(__DIR__ . '/../uploads/evidence/' . $missingFn, $bak);
    }

    echo "\n=== 4. Authenticated Admin Screenshot Route & Security Tests ===\n";
    $baseUrl = 'http://127.0.0.1:8000';
    $testFn = (string)($snap1['file_name'] ?? '');
    $unauthImg = snapHttp("{$baseUrl}/admin.php?tab=verification&evidence_file=" . urlencode($testFn));
    snapCheck('Unauthenticated user blocked from evidence route (401/302)', in_array($unauthImg['code'], [302, 401, 403], true), "code={$unauthImg['code']}");

    $doLogin = static function (string $email, string $pass, string $ck) use ($baseUrl): void {
        $lp = snapHttp("{$baseUrl}/auth/login.php", $ck);
        $tok = '';
        if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $lp['body'], $m)) {
            $tok = $m[1];
        }
        snapHttp("{$baseUrl}/auth/login.php", $ck, ['csrf_token' => $tok, 'email' => $email, 'password' => $pass], true);
    };

    $doLogin('techpulse@brand.io', 'password123', $brandCookie);
    $brandImg = snapHttp("{$baseUrl}/admin.php?tab=verification&evidence_file=" . urlencode($testFn), $brandCookie);
    snapCheck('Non-admin Brand user blocked from admin screenshot route', in_array($brandImg['code'], [401, 403], true) || str_contains($brandImg['body'], 'Access Restricted'), "code={$brandImg['code']}");

    $doLogin('admin@creatortrust.io', 'password123', $adminCookie);
    $travImg = snapHttp("{$baseUrl}/admin.php?tab=verification&evidence_file=" . urlencode('../../config/database.php'), $adminCookie);
    snapCheck('Directory traversal attempt blocked cleanly', in_array($travImg['code'], [400, 404], true), "code={$travImg['code']}");

    $admImg = snapHttp("{$baseUrl}/admin.php?tab=verification&evidence_file=" . urlencode($testFn), $adminCookie);
    snapCheck('Authenticated Admin streams valid PNG screenshot (HTTP 200)', $admImg['code'] === 200 && stripos($admImg['headers'], 'image/png') !== false && strlen($admImg['body']) > 1000, "code={$admImg['code']},bytes=" . strlen($admImg['body']));

    $admDl = snapHttp("{$baseUrl}/admin.php?tab=verification&evidence_file=" . urlencode($testFn) . '&download=1', $adminCookie);
    snapCheck('Admin Download Screenshot serves attachment header cleanly', $admDl['code'] === 200 && stripos($admDl['headers'], 'attachment;') !== false, "code={$admDl['code']}");

    $tlRes = snapHttp("{$baseUrl}/admin.php?tab=verification&verif_timeline_id={$createdCid}", $adminCookie);
    $tlJson = json_decode($tlRes['body'], true);
    snapCheck('verif_timeline_id JSON contains 3-stage checkpoints + comparison metadata', $tlRes['code'] === 200 && is_array($tlJson) && count($tlJson['three_stages'] ?? []) === 3 && !empty($tlJson['comparison']['can_compare_side_by_side']), "code={$tlRes['code']}");

    echo "\n=== 5. Failed / Invalid Link Never Marked Completed or Captured ===\n";
    $campBad = DemoDataService::createCampaign([
        'title' => 'E2E Failed Capture ' . time(),
        'description' => 'Invalid URL test',
        'budget' => 5000,
        'platform' => 'instagram',
        'category' => 'Tech',
        'creator_id' => (int)$creator['id'],
    ], (int)$brand['id']);
    $failedCid = (int)($campBad['id'] ?? 0);
    DemoDataService::submitDeliverable($failedCid, 'http://127.0.0.1/invalid-local', (int)$creator['id'], 'instagram');
    $badDeliv = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? LIMIT 1", [$failedCid]);
    snapCheck('Invalid URL fails link check & never marks capture_status CAPTURED', ($badDeliv['link_status'] ?? '') === 'INVALID_LINK' && ($badDeliv['capture_status'] ?? '') !== 'CAPTURED');
} finally {
    foreach ([$createdCid, $failedCid] as $cleanCid) {
        if ($cleanCid > 0) {
            Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cleanCid]);
            Database::execute("DELETE FROM link_verifications WHERE campaign_id = ?", [$cleanCid]);
            Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$cleanCid]);
            Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$cleanCid]);
            Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$cleanCid]);
            Database::execute("DELETE FROM notifications WHERE link LIKE ?", ["%id={$cleanCid}%"]);
            Database::execute("DELETE FROM campaigns WHERE id = ?", [$cleanCid]);
            foreach (glob(__DIR__ . "/../uploads/evidence/*_{$cleanCid}_*") ?: [] as $gf) {
                @unlink($gf);
            }
        }
    }
    foreach ($capturedFiles as $cf) {
        $p = __DIR__ . '/../uploads/evidence/' . basename($cf);
        if (is_file($p)) {
            @unlink($p);
        }
    }
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origBrandBal, (int)$brand['id']]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origCreatorBal, (int)$creator['id']]);
    @unlink($adminCookie);
    @unlink($brandCookie);
}

echo "\n3-Stage Snapshots E2E Summary: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
