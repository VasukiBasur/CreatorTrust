<?php
/**
 * CreatorTrust — Comprehensive Automatic Link Verification, Playwright Screenshot Capture & Retention E2E Suite
 * Exercises real HTTP endpoints, Node Playwright Chrome capture, CLI cron worker, RBAC isolation,
 * edge cases (invalid, inaccessible, 404/removed, duplicate), and full cleanup.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function avCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo " [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function avHttp(string $url, ?string $cookie = null, array|string|null $post = null, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    if ($cookie !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    }
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [
        'code' => $code,
        'headers' => is_string($raw) ? substr($raw, 0, $hdrSize) : '',
        'body' => is_string($raw) ? substr($raw, $hdrSize) : '',
    ];
}

function avExtractCsrf(string $html): string {
    return preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m) ? $m[1] : '';
}

function avLogin(string $email, string $password = 'password123'): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_av_');
    $pg = avHttp("{$baseUrl}/auth/login.php", $cookie);
    $csrf = avExtractCsrf($pg['body']);
    avHttp("{$baseUrl}/auth/login.php", $cookie, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]), true);
    return $cookie;
}

if (!Database::isConnected()) {
    echo "[FAIL] MySQL unavailable.\n";
    exit(1);
}

echo "=================================================================\n";
echo "  CREATORTRUST — AUTO VERIFICATION & PLAYWRIGHT E2E SUITE\n";
echo "=================================================================\n\n";

$brandA = Database::fetch("SELECT * FROM users WHERE id = 2 AND role = 'brand' LIMIT 1");
$brandB = Database::fetch("SELECT * FROM users WHERE id = 3 AND role = 'brand' LIMIT 1");
$creatorA = Database::fetch("SELECT * FROM users WHERE id = 4 AND role = 'creator' LIMIT 1");
$creatorB = Database::fetch("SELECT * FROM users WHERE id = 5 AND role = 'creator' LIMIT 1");
$adminUser = Database::fetch("SELECT * FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");

avCheck('0. Precheck: Test personas exist in MySQL', (bool)($brandA && $brandB && $creatorA && $creatorB && $adminUser));

$brandACookie = avLogin($brandA['email']);
$brandBCookie = avLogin($brandB['email']);
$creatorACookie = avLogin($creatorA['email']);
$creatorBCookie = avLogin($creatorB['email']);
$adminCookie = avLogin($adminUser['email']);

$brandOrigBal = (float)$brandA['simulated_balance'];
$creatorOrigBal = (float)$creatorA['simulated_balance'];
$createdCid = 0;
$test2Cid = 0;
$capturedFilesToClean = [];

try {
    // 1. Setup campaign assigned to Creator A
    $title = 'E2E Auto Verify Test ' . uniqid();
    $campRes = DemoDataService::createCampaign([
        'title' => $title,
        'description' => 'Automated Playwright verification workflow test campaign.',
        'requirements' => 'Submit public YouTube video link.',
        'budget' => 10000,
        'platform' => 'youtube',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Video',
        'retention_days' => 30,
        'deadline' => date('Y-m-d', strtotime('+14 days')),
    ], (int)$brandA['id']);
    $createdCid = (int)($campRes['id'] ?? 0);
    $app = DemoDataService::applyToCampaign($createdCid, (int)$creatorA['id'], 'Ready for auto verification.');
    DemoDataService::acceptApplication((int)($app['offer_id'] ?? 0), (int)$brandA['id']);
    DemoDataService::fundBrandEscrow($createdCid, (int)$brandA['id']);
    avCheck('1.1 Collaboration accepted & escrow funded cleanly', $createdCid > 0);

    // 2. Creator rejects invalid / SSRF / unauthorized URLs AND rejects duplicate submission after valid submit
    $invUrl1 = DemoDataService::submitCreatorDeliverable((int)$creatorA['id'], $createdCid, 'ftp://bad.example.com/clip');
    $invUrl2 = DemoDataService::submitCreatorDeliverable((int)$creatorA['id'], $createdCid, 'https://127.0.0.1/secret');
    $invUrl3 = ContentVerificationService::validateUrlAndDetectPlatform('not-a-valid-url');
    avCheck(
        '2.1 Invalid format, non-HTTPS, non-allowlisted & SSRF URLs blocked accurately',
        empty($invUrl1['success']) && empty($invUrl2['success']) && ($invUrl3['link_status'] ?? '') === 'INVALID_LINK'
    );

    // 3. Creator submits valid public YouTube URL via HTTP POST -> URL saved, NO automatic VERIFIED status before Brand approval!
    $crPg = avHttp("{$baseUrl}/campaigns/index.php?view=my", $creatorACookie, null, true);
    $crCsrf = avExtractCsrf($crPg['body']);
    $subResp = avHttp("{$baseUrl}/campaigns/index.php?view=my", $creatorACookie, http_build_query([
        'csrf_token' => $crCsrf,
        'creator_submit_deliverable' => '1',
        'campaign_id' => $createdCid,
        'content_url' => 'https://www.youtube.com/watch?v=aqWaHVynmcQ',
    ]), true);
    $delivRow = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$createdCid]);
    $delivId = (int)($delivRow['id'] ?? 0);
    $lvPreCount = (int)(Database::fetch("SELECT COUNT(*) AS c FROM link_verifications WHERE deliverable_id = ?", [$delivId])['c'] ?? 0);
    $vlPreRows = $delivId > 0 ? Database::query("SELECT check_number, status, executed_at FROM verification_logs WHERE deliverable_id = ? ORDER BY check_number ASC", [$delivId]) : [];
    $allPrePending = count($vlPreRows) === 3 && count(array_filter($vlPreRows, fn($r) => $r['status'] === 'PENDING' && $r['executed_at'] === null)) === 3;
    $dupSubmit = DemoDataService::submitCreatorDeliverable((int)$creatorA['id'], $createdCid, 'https://www.youtube.com/watch?v=aqWaHVynmcQ');
    $preApproveRecheck = ContentVerificationService::runRetentionRecheck($delivId, (int)$brandA['id'], 'MANUAL_RECHECK', false);
    avCheck(
        '3.1 Submission alone does NOT mark URL VERIFIED (stays PENDING, 0/3 checks), blocks duplicate & blocks pre-approval verification',
        $delivId > 0
        && ($delivRow['link_status'] ?? '') === 'PENDING'
        && ($delivRow['status'] ?? '') === 'PENDING'
        && ($delivRow['brand_review_status'] ?? '') === 'PENDING'
        && (int)($delivRow['current_check_count'] ?? -1) === 0
        && $lvPreCount === 0
        && $allPrePending
        && empty($dupSubmit['success'])
        && empty($preApproveRecheck['success']),
        "linkSt=" . ($delivRow['link_status'] ?? '') . ",chk=" . ($delivRow['current_check_count'] ?? -1)
    );

    // 3.2 Brand approves submitted deliverable -> triggers Check #1 (Hour 1) link verification & keeps Check #2 & #3 PENDING
    $brPgInit = avHttp("{$baseUrl}/brand.php?tab=deliverables", $brandACookie, null, true);
    $brCsrf = avExtractCsrf($brPgInit['body']);
    avHttp("{$baseUrl}/brand.php?tab=deliverables", $brandACookie, http_build_query([
        'csrf_token' => $brCsrf,
        'brand_action' => 'review_deliverable',
        'deliverable_id' => $delivId,
        'decision' => 'APPROVED',
        'review_notes' => 'Approved to initiate automated verification & retention checks.',
    ]), true);
    $delivAfterApp = Database::fetch("SELECT * FROM deliverables WHERE id = ?", [$delivId]);
    $lvRow = Database::fetch("SELECT * FROM link_verifications WHERE deliverable_id = ? ORDER BY id DESC LIMIT 1", [$delivId]);
    $vlPostApp = Database::query("SELECT check_number, status, executed_at FROM verification_logs WHERE deliverable_id = ? ORDER BY check_number ASC", [$delivId]);
    avCheck(
        '3.2 Brand approval starts verification: Check #1 (Hour 1) runs (VERIFIED, HTTP 200), link_verifications saved, Check #2 & #3 remain PENDING',
        ($delivAfterApp['brand_review_status'] ?? '') === 'APPROVED'
        && ($delivAfterApp['link_status'] ?? '') === 'VERIFIED'
        && (int)($delivAfterApp['link_http_code'] ?? 0) === 200
        && !empty($delivAfterApp['link_last_checked_at'])
        && (int)($delivAfterApp['current_check_count'] ?? 0) === 1
        && !empty($lvRow)
        && ($vlPostApp[0]['status'] ?? '') === 'VERIFIED' && !empty($vlPostApp[0]['executed_at'])
        && ($vlPostApp[1]['status'] ?? '') === 'PENDING'
        && ($vlPostApp[2]['status'] ?? '') === 'PENDING',
        "linkSt=" . ($delivAfterApp['link_status'] ?? '') . ",chk=" . ($delivAfterApp['current_check_count'] ?? 0)
    );

    // 4. Wait for background Playwright capture OR execute capture worker synchronously for deliverable
    $workerOut = [];
    $snapRow = null;
    for ($wait = 0; $wait < 24; $wait++) {
        $snapRow = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED' ORDER BY id DESC LIMIT 1", [$delivId]);
        if ($snapRow) {
            break;
        }
        sleep(1);
    }
    if (!$snapRow) {
        exec('php ' . escapeshellarg(__DIR__ . '/../cli/run_retention_worker.php') . ' --deliverable-id=' . $delivId . ' --check-number=1 --capture-only', $workerOut);
        $snapRow = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED' ORDER BY id DESC LIMIT 1", [$delivId]);
    }
    $snapFname = (string)($snapRow['file_name'] ?? '');
    $snapAbs = $snapFname !== '' ? (__DIR__ . '/../uploads/evidence/' . $snapFname) : '';
    if ($snapAbs !== '' && is_file($snapAbs)) {
        $capturedFilesToClean[] = $snapAbs;
    }

    // Also test duplicate event_key prevention on screenshot capture!
    $dupCap = ContentVerificationService::capturePageScreenshot($createdCid, $delivId, (int)$creatorA['id'], 'https://www.youtube.com/watch?v=aqWaHVynmcQ', 1, 'Hour 1', (string)($snapRow['event_key'] ?? 'evt_dup_none'));
    avCheck(
        '4.1 Playwright Chrome captured real page PNG (> 20 KB) into content_snapshots & prevented duplicate capture for same event_key',
        !empty($snapRow)
        && str_starts_with($snapFname, 'auto_')
        && is_file($snapAbs)
        && filesize($snapAbs) > 20000
        && !empty($dupCap['duplicate'])
    );

    // 5. Brand 5-section Deliverables & Verification view + Snapshot stream + Download Evidence + RBAC isolation
    $brdDelivPg = avHttp("{$baseUrl}/brand.php?tab=deliverables", $brandACookie, null, true);
    $hasAll5Sections = str_contains($brdDelivPg['body'], 'id="brd-section-deliverables"')
        && str_contains($brdDelivPg['body'], 'id="brd-section-link-verification"')
        && str_contains($brdDelivPg['body'], 'id="brd-section-snapshots"')
        && str_contains($brdDelivPg['body'], 'id="brd-section-retention"')
        && str_contains($brdDelivPg['body'], 'id="brd-section-history"')
        && str_contains($brdDelivPg['body'], $snapFname);

    $brdViewSnap = avHttp("{$baseUrl}/brand.php?tab=deliverables&snapshot_file=" . urlencode($snapFname), $brandACookie, null, false);
    $brdDlSnap = avHttp("{$baseUrl}/brand.php?tab=deliverables&snapshot_file=" . urlencode($snapFname) . '&download=1', $brandACookie, null, false);
    $brdCrossSnap = avHttp("{$baseUrl}/brand.php?tab=deliverables&snapshot_file=" . urlencode($snapFname), $brandBCookie, null, false);
    avCheck(
        '5.1 Brand sees all 5 Deliverables sections, streams & downloads real Playwright PNG (200 owner, attachment header, 403 Brand B)',
        $brdDelivPg['code'] === 200
        && $hasAll5Sections
        && $brdViewSnap['code'] === 200
        && $brdDlSnap['code'] === 200 && stripos($brdDlSnap['headers'], 'Content-Disposition: attachment') !== false
        && $brdCrossSnap['code'] === 403
    );

    // 6. Admin Console views Content Verification Monitor, Capture Snapshot & streams/downloads evidence
    $admPg = avHttp("{$baseUrl}/admin.php?tab=verification&verif_search=" . urlencode($title), $adminCookie, null, true);
    $admDlSnap = avHttp("{$baseUrl}/admin.php?tab=verification&evidence_file=" . urlencode($snapFname) . '&download=1', $adminCookie, null, false);
    avCheck(
        '6.1 Admin inspects Content Verification Monitor, Capture Snapshot & downloads Playwright evidence (200)',
        $admPg['code'] === 200
        && str_contains($admPg['body'], 'Content Verification &amp; Verification Logs')
        && str_contains($admPg['body'], $snapFname)
        && $admDlSnap['code'] === 200
        && stripos($admDlSnap['headers'], 'Content-Disposition: attachment') !== false
    );

    // 7. Creator Dashboard shows simplified Submission & Brand Review status (zero SSRF internals) & enforces snapshot RBAC
    $crMyPg = avHttp("{$baseUrl}/campaigns/index.php?view=my&section=deliverables", $creatorACookie, null, true);
    $crVerifPg = avHttp("{$baseUrl}/verification.php", $creatorACookie, null, true);
    $crOwnSnap = avHttp("{$baseUrl}/campaigns/index.php?snapshot_file=" . urlencode($snapFname), $creatorACookie, null, false);
    $crCrossSnap = avHttp("{$baseUrl}/campaigns/index.php?snapshot_file=" . urlencode($snapFname), $creatorBCookie, null, false);
    avCheck(
        '7.1 Creator views clean submission status (no SSRF probe internals) + owns snapshot stream (200 own, 403 Creator B)',
        $crMyPg['code'] === 200
        && str_contains($crMyPg['body'], 'crtSubmissionHistoryTable')
        && $crVerifPg['code'] === 200
        && str_contains($crVerifPg['body'], 'My Submitted Deliverables')
        && !str_contains($crVerifPg['body'], 'Live SSRF &amp; Verification Tester')
        && $crOwnSnap['code'] === 200
        && $crCrossSnap['code'] === 403
    );

    // 8. Scheduled Retention Worker executes Check #2 (Hour 12) & Check #3 (Hour 24) -> all 3 checkpoints recorded cleanly with timestamps!
    $cronOut2 = [];
    $cronOut3 = [];
    exec('php ' . escapeshellarg(__DIR__ . '/../cli/run_retention_worker.php') . ' --deliverable-id=' . $delivId, $cronOut2);
    exec('php ' . escapeshellarg(__DIR__ . '/../cli/run_retention_worker.php') . ' --deliverable-id=' . $delivId, $cronOut3);
    $all3Logs = Database::query("SELECT check_number, status, executed_at FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) ORDER BY check_number ASC", [$delivId]);
    $all3Recorded = count($all3Logs) === 3 && count(array_filter($all3Logs, fn($r) => $r['status'] === 'VERIFIED' && !empty($r['executed_at']))) === 3;
    $lvCountAfterCron = count(Database::query("SELECT id FROM link_verifications WHERE deliverable_id = ? AND verification_source IN ('CRON_WORKER','MANUAL_RECHECK')", [$delivId]));
    $snapAllRows = Database::query("SELECT file_name FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED'", [$delivId]);
    foreach ($snapAllRows as $sr) {
        if (!empty($sr['file_name'])) {
            $capturedFilesToClean[] = __DIR__ . '/../uploads/evidence/' . $sr['file_name'];
        }
    }
    avCheck(
        '8.1 Retention worker executes Hour 12 & Hour 24 checks -> all 3 checkpoints recorded separately with timestamps & Playwright snapshots',
        $all3Recorded && $lvCountAfterCron >= 2 && count($snapAllRows) >= 2,
        "logs=" . count($all3Logs) . ",snaps=" . count($snapAllRows)
    );

    // 9. Edge cases + Failed Check blocks Final Escrow Release:
    // 9a) Restricted/Inaccessible platform link NEVER marked Invalid Link or Removed & never fakes screenshot!
    $probeInacc = ContentVerificationService::probeUrlAccessibility('https://www.instagram.com/p/C9FakeRestrictedDemoLinkCheck/');
    // Create a 2nd test deliverable with an unavailable / removed YouTube video URL & approve it so verification checks run and fail honestly!
    $camp2Res = DemoDataService::createCampaign([
        'title' => 'E2E Removed Link Guard ' . uniqid(),
        'description' => 'Testing unavailable vs removed URL classification & failed check payout block.',
        'budget' => 5000,
        'platform' => 'youtube',
        'category' => 'General',
        'deliverable_type' => 'Video',
        'deadline' => date('Y-m-d', strtotime('+10 days')),
        'milestone_1_pct' => 10,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 50,
    ], (int)$brandA['id']);
    $test2Cid = (int)($camp2Res['id'] ?? 0);
    $app2 = DemoDataService::applyToCampaign($test2Cid, (int)$creatorA['id'], 'Test 2.');
    DemoDataService::acceptApplication((int)($app2['offer_id'] ?? 0), (int)$brandA['id']);
    DemoDataService::fundBrandEscrow($test2Cid, (int)$brandA['id']);
    Database::execute(
        "INSERT INTO deliverables (campaign_id, creator_id, content_url, platform, status, brand_review_status) VALUES (?, ?, ?, 'youtube', 'PENDING', 'APPROVED')",
        [$test2Cid, (int)$creatorA['id'], 'https://www.youtube.com/watch?v=NonExistentVideo999999']
    );
    $did2 = (int)Database::lastInsertId();
    $resRemoved = ContentVerificationService::verifyDeliverableNow($did2, true, 'AUTO_SUBMIT', 'Hour 1', 1, null, 'test_removed_' . $did2, (int)$creatorA['id']);
    // Simulate failed verification / removed link -> final milestone (Stage 3) & full release must be strictly blocked!
    Database::execute("UPDATE deliverables SET status = 'FAILED', link_status = 'FAILED', retention_status = 'REMOVED' WHERE id = ?", [$did2]);
    Database::execute("UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ?", [$test2Cid]);
    DemoDataService::syncCampaignMilestoneStatuses($test2Cid);
    $msFail3 = Database::fetch("SELECT id, status FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 3", [$test2Cid]);
    $blockMs3 = DemoDataService::releaseMilestoneEscrow((int)$msFail3['id'], (int)$brandA['id']);
    $blockFull = DemoDataService::releaseBrandEscrow($test2Cid, (int)$brandA['id']);
    $camp2AfterBlock = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$test2Cid]);
    avCheck(
        '9.1 Failed/404 link classified honestly (CAPTURE_UNAVAILABLE, no fake PNG), restricted link not INVALID_LINK, & failed check blocks final escrow release',
        !in_array($probeInacc['link_status'], ['INVALID_LINK'], true)
        && ($resRemoved['capture_status'] ?? '') === 'CAPTURE_UNAVAILABLE'
        && empty($resRemoved['screenshot_filename'])
        && in_array($resRemoved['link_status'], ['FAILED', 'INACCESSIBLE'], true)
        && ($msFail3['status'] ?? '') === 'PENDING'
        && empty($blockMs3['success'])
        && empty($blockFull['success'])
        && ($camp2AfterBlock['status'] ?? '') === 'REVIEW_REQUIRED'
    );
} finally {
    foreach ([$createdCid, $test2Cid] as $cidClean) {
        if ($cidClean > 0) {
            Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM link_verifications WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM notifications WHERE related_campaign_id = ? OR link LIKE ?", [$cidClean, "%id={$cidClean}%"]);
            Database::execute("DELETE FROM campaigns WHERE id = ?", [$cidClean]);
            foreach (glob(__DIR__ . "/../uploads/evidence/*_{$cidClean}_*") ?: [] as $gf) {
                @unlink($gf);
            }
        }
    }
    foreach (array_unique($capturedFilesToClean) as $cf) {
        if (is_file($cf)) {
            @unlink($cf);
        }
    }
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$brandOrigBal, (int)$brandA['id']]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$creatorOrigBal, (int)$creatorA['id']]);
    foreach ([$brandACookie, $brandBCookie, $creatorACookie, $creatorBCookie, $adminCookie] as $ck) {
        if (is_file($ck)) {
            @unlink($ck);
        }
    }
}

echo PHP_EOL . "=================================================================\n";
echo "  AUTO VERIFICATION & PLAYWRIGHT SUMMARY: {$pass} passed / {$fail} failed\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
