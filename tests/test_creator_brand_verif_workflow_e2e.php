<?php
/**
 * CreatorTrust — E2E Verification Reorganization & Creator Horizontal Navigation Suite
 * Verifies:
 *  1. Creator verification.php has only "Submit Content & Deliverables" + "My Submitted Deliverables"
 *     with zero SSRF tester, resolved IP, latency, Run Verification Probe, or retention queue controls.
 *  2. All 6 platforms (YouTube, Instagram, TikTok, Facebook, X, LinkedIn) appear cleanly, including Facebook.
 *  3. Brand deliverables tab hosts Automated Verification Center, Live SSRF & Verification Tester,
 *     Run Verification Probe, Link Verification, Content Snapshots, Retention Queue & History.
 *  4. Complete workflow: Creator submits URL -> DB stored -> Auto Link Verification + Playwright Screenshot
 *     + Scheduled Hour 1/12/24 -> Brand reviews & approves -> Creator sees Approved submission status.
 *  5. Creator horizontal top navigation across all routes (zero #appSidebar, active states, Admin #adminSidebar intact).
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$baseUrl = 'http://127.0.0.1:8000';
$passed = 0;
$failed = 0;

function wfCheck(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail ? " -> {$detail}" : "") . "\n";
    }
}

function wfHttp(string $url, string $cookieFile, ?array $postData = null, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($postData !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrLen = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = $raw !== false ? substr($raw, 0, $hdrLen) : '';
    $body = $raw !== false ? substr($raw, $hdrLen) : '';
    return ['code' => $code, 'headers' => $headers, 'body' => $body];
}

function wfExtractCsrf(string $html): string {
    return preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

function wfLogin(string $email, string $pass, string $cookieFile, string $baseUrl): bool {
    $lp = wfHttp("{$baseUrl}/auth/login.php", $cookieFile);
    $csrf = wfExtractCsrf($lp['body']);
    $res = wfHttp("{$baseUrl}/auth/login.php", $cookieFile, [
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $pass,
    ]);
    return str_contains($res['body'], 'Logout') || str_contains($res['body'], 'Sign Out') || str_contains($res['body'], 'CreatorTrust');
}

if (!Database::isConnected()) {
    fwrite(STDERR, "DB connection failed.\n");
    exit(1);
}

$creatorCookie = tempnam(sys_get_temp_dir(), 'wf_cr_');
$brandCookie = tempnam(sys_get_temp_dir(), 'wf_br_');
$adminCookie = tempnam(sys_get_temp_dir(), 'wf_ad_');

$creator = Database::fetch("SELECT id, email, simulated_balance FROM users WHERE id = 4 AND role = 'creator' LIMIT 1");
$brand = Database::fetch("SELECT id, email, simulated_balance FROM users WHERE id = 2 AND role = 'brand' LIMIT 1");
$admin = Database::fetch("SELECT id, email FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");

if (!$creator || !$brand || !$admin) {
    fwrite(STDERR, "Demo seed users missing.\n");
    exit(1);
}

$brandOrigBal = (float)$brand['simulated_balance'];
$creatorOrigBal = (float)$creator['simulated_balance'];
$createdCid = 0;
$capturedFiles = [];

try {
    wfLogin($creator['email'], 'password123', $creatorCookie, $baseUrl);
    wfLogin($brand['email'], 'password123', $brandCookie, $baseUrl);
    wfLogin($admin['email'], 'password123', $adminCookie, $baseUrl);

    // 1. Creator verification.php contains clean submission UI & zero SSRF/Engine/Probe leaks
    $crVerif = wfHttp("{$baseUrl}/verification.php", $creatorCookie);
    $forbiddenCreatorTerms = [
        'Automated Content Verification Center',
        'Live SSRF &amp; Verification Tester',
        'Run Verification Probe',
        'Resolved IP',
        'Active Deliverables &amp; Retention Monitoring Queue',
        'Verification Engine Online',
    ];
    $noLeak = true;
    $leaked = '';
    foreach ($forbiddenCreatorTerms as $term) {
        if (str_contains($crVerif['body'], $term)) {
            $noLeak = false;
            $leaked = $term;
            break;
        }
    }
    $hasRequiredForm = str_contains($crVerif['body'], 'Submit Content &amp; Deliverables')
        && str_contains($crVerif['body'], 'crtSubmitPlatformSelect')
        && str_contains($crVerif['body'], '<option value="facebook"')
        && str_contains($crVerif['body'], 'Submit Deliverable')
        && str_contains($crVerif['body'], 'My Submitted Deliverables');
    wfCheck('1.1 Creator verification.php exposes clean submission portal (with Facebook) & hides SSRF/Probe/Engine details', $crVerif['code'] === 200 && $noLeak && $hasRequiredForm, $leaked);

    // 2. Creator horizontal navigation works across all Creator pages without sidebar & Admin keeps sidebar
    $crRoutes = [
        '/dashboard.php',
        '/campaigns/index.php?view=available',
        '/campaigns/offers.php?tab=applications',
        '/campaigns/offers.php?tab=invitations',
        '/campaigns/index.php?view=my',
        '/campaigns/index.php?view=my&section=deliverables',
        '/verification.php',
        '/contracts.php',
        '/escrow.php',
        '/profile.php',
    ];
    $navOk = true;
    $navBad = [];
    foreach ($crRoutes as $rt) {
        $pg = wfHttp("{$baseUrl}{$rt}", $creatorCookie);
        $hasErr = preg_match('/(Fatal error|Warning:|Parse error|Uncaught)/i', $pg['body']);
        $ok = ($pg['code'] === 200) && !$hasErr
            && str_contains($pg['body'], 'id="crtHorizNav"')
            && !str_contains($pg['body'], 'id="appSidebar"')
            && str_contains($pg['body'], 'crt-top-shell');
        if (!$ok) {
            $navOk = false;
            $navBad[] = $rt . "(code={$pg['code']})";
        }
    }
    $adPg = wfHttp("{$baseUrl}/admin.php?tab=overview", $adminCookie);
    wfCheck('2.1 All 10 Creator pages use horizontal top nav without sidebar & Admin uses #admHorizNav without sidebar', $navOk && $adPg['code'] === 200 && str_contains($adPg['body'], 'id="admHorizNav"') && !str_contains($adPg['body'], 'id="adminSidebar"'), implode(', ', $navBad));

    // 3. Brand verification page hosts moved features & Live SSRF Probe works + Creator visiting verification as Brand redirects cleanly
    $brRedir = wfHttp("{$baseUrl}/verification.php", $brandCookie, null, false);
    $brDeliv = wfHttp("{$baseUrl}/brand.php?tab=deliverables", $brandCookie);
    $brCsrf = wfExtractCsrf($brDeliv['body']);
    $probePost = wfHttp("{$baseUrl}/brand.php?tab=deliverables", $brandCookie, [
        'csrf_token' => $brCsrf,
        'brand_action' => 'run_ssrf_probe',
        'redirect_tab' => 'deliverables',
        'test_url' => 'https://www.youtube.com/watch?v=aqWaHVynmcQ',
    ]);
    wfCheck(
        '3.1 Brand hosts Automated Verification Center + SSRF Tester + Probe executes live; Brand/Admin redirect away from Creator verification.php',
        in_array($brRedir['code'], [301, 302], true)
        && str_contains($brDeliv['body'], 'Deliverables &amp; Automated Content Verification Center')
        && str_contains($brDeliv['body'], 'Live SSRF &amp; Verification Tester')
        && str_contains($brDeliv['body'], 'Run Verification Probe')
        && $probePost['code'] === 200
        && str_contains($probePost['body'], 'Resolved IP:')
    );

    // 4. End-to-End Campaign -> Creator Submission (Facebook mismatch blocked, YouTube live link accepted) -> Auto Verif + Screenshot -> Brand Approval -> Creator sees Approved
    $campRes = DemoDataService::createCampaign([
        'title' => 'Workflow E2E Test ' . uniqid(),
        'description' => 'Testing Creator submission to Brand verification & milestone approval.',
        'budget' => 15000,
        'platform' => 'youtube',
        'category' => 'Technology',
        'deliverable_type' => 'Dedicated Review Video',
        'retention_hours' => 24,
        'retention_days' => 15,
        'deadline' => date('Y-m-d', strtotime('+20 days')),
    ], (int)$brand['id']);
    $createdCid = (int)($campRes['id'] ?? 0);
    DemoDataService::approveCampaign($createdCid, (int)$admin['id'], 'Approved.');
    $app = DemoDataService::applyToCampaign($createdCid, (int)$creator['id'], 'Ready to film.');
    DemoDataService::acceptApplication((int)($app['offer_id'] ?? 0), (int)$brand['id']);
    DemoDataService::fundBrandEscrow($createdCid, (int)$brand['id']);

    // 4a) Facebook domain mismatch guard works cleanly
    $fbCheck = ContentVerificationService::validateUrlAndDetectPlatform('https://www.facebook.com/watch/?v=123456789');
    $mismatchRes = DemoDataService::submitCreatorDeliverable((int)$creator['id'], $createdCid, 'https://www.youtube.com/watch?v=aqWaHVynmcQ', 'facebook');
    wfCheck('4.1 Facebook platform detection supported & platform/domain mismatch blocked clearly', ($fbCheck['valid'] ?? false) && ($fbCheck['platform'] ?? '') === 'facebook' && empty($mismatchRes['success']) && str_contains((string)($mismatchRes['error'] ?? ''), 'Facebook'));

    // 4b) Creator submits via verification.php HTTP POST -> auto link verification + background Playwright snapshot
    $crFormPg = wfHttp("{$baseUrl}/verification.php?campaign_id={$createdCid}", $creatorCookie);
    $crCsrf = wfExtractCsrf($crFormPg['body']);
    $subPost = wfHttp("{$baseUrl}/verification.php", $creatorCookie, [
        'csrf_token' => $crCsrf,
        'submit_creator_deliverable' => '1',
        'campaign_id' => (string)$createdCid,
        'platform' => 'youtube',
        'content_url' => 'https://www.youtube.com/watch?v=aqWaHVynmcQ',
    ]);
    $delivRow = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? LIMIT 1", [$createdCid]);
    $delivId = (int)($delivRow['id'] ?? 0);
    // Wait briefly for the background Playwright capture worker triggered by submit, or execute capture-only fallback
    $snapRow = null;
    if ($delivId > 0) {
        for ($w = 0; $w < 12; $w++) {
            $snapRow = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED' ORDER BY id DESC LIMIT 1", [$delivId]);
            if ($snapRow) {
                break;
            }
            sleep(1);
        }
        if (!$snapRow) {
            $wOut = [];
            exec('php ' . escapeshellarg(__DIR__ . '/../cli/run_retention_worker.php') . ' --deliverable-id=' . $delivId . ' --capture-only', $wOut);
            $snapRow = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED' ORDER BY id DESC LIMIT 1", [$delivId]);
        }
        if (!empty($snapRow['file_name'])) {
            $capturedFiles[] = __DIR__ . '/../uploads/evidence/' . $snapRow['file_name'];
        }
    }
    $lvRow = Database::fetch("SELECT * FROM link_verifications WHERE deliverable_id = ? ORDER BY id DESC LIMIT 1", [$delivId]);
    $vlogs = Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? ORDER BY check_number ASC", [$delivId]);

    $d42 = sprintf(
        'code=%d msg=%d sub=%d lv=%s http=%d snap=%s vlogs=%d',
        $subPost['code'],
        (int)str_contains($subPost['body'], 'Deliverable submitted successfully!'),
        (int)str_contains($subPost['body'], 'Under Verification'),
        (string)($lvRow['link_status'] ?? 'NONE'),
        (int)($lvRow['http_status_code'] ?? 0),
        (string)($snapRow['file_name'] ?? 'NONE'),
        count($vlogs)
    );
    wfCheck(
        '4.2 Creator submission creates deliverable + link_verification (VERIFIED HTTP 200) + Playwright snapshot + Hour 1/12/24 schedule & shows Under Verification',
        $subPost['code'] === 200
        && str_contains($subPost['body'], 'Deliverable submitted successfully!')
        && str_contains($subPost['body'], 'Under Verification')
        && ($lvRow['link_status'] ?? '') === 'VERIFIED'
        && (int)($lvRow['http_status_code'] ?? 0) === 200
        && !empty($snapRow['file_name'])
        && count($vlogs) >= 3,
        $d42
    );

    // 4c) Complete remaining scheduled retention checks (Hour 12 & Hour 24) -> Creator sees Verified, then Brand approves -> Creator sees Approved!
    DemoDataService::runAcceleratedVerification($createdCid);
    $crVerifiedPg = wfHttp("{$baseUrl}/verification.php", $creatorCookie);

    $brDeliv2 = wfHttp("{$baseUrl}/brand.php?tab=deliverables", $brandCookie);
    $brCsrf2 = wfExtractCsrf($brDeliv2['body']);
    $approvePost = wfHttp("{$baseUrl}/brand.php?tab=deliverables", $brandCookie, [
        'csrf_token' => $brCsrf2,
        'brand_action' => 'review_deliverable',
        'deliverable_id' => (string)$delivId,
        'decision' => 'APPROVED',
        'review_notes' => 'Great production quality and disclosure.',
    ]);
    $crAfterApprove = wfHttp("{$baseUrl}/verification.php", $creatorCookie);
    wfCheck(
        '4.3 Automated retention verification -> Creator sees Verified -> Brand approves deliverable -> Creator sees Approved + feedback',
        str_contains($crVerifiedPg['body'], 'Verified')
        && $approvePost['code'] === 200
        && str_contains($crAfterApprove['body'], 'Approved')
        && str_contains($crAfterApprove['body'], 'Great production quality and disclosure.')
    );
} finally {
    if ($createdCid > 0) {
        Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM link_verifications WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM notifications WHERE link LIKE ?", ["%id={$createdCid}%"]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$createdCid]);
    }
    foreach (array_unique($capturedFiles) as $cf) {
        if (is_file($cf)) @unlink($cf);
    }
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$brandOrigBal, (int)$brand['id']]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$creatorOrigBal, (int)$creator['id']]);
    foreach ([$creatorCookie, $brandCookie, $adminCookie] as $ck) {
        if (is_file($ck)) @unlink($ck);
    }
}

echo "\n=================================================================\n";
echo "CREATOR & BRAND VERIFICATION WORKFLOW E2E: {$passed} passed, {$failed} failed\n";
echo "=================================================================\n";
exit($failed > 0 ? 1 : 0);
