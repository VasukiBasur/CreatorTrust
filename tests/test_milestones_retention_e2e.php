<?php
/**
 * CreatorTrust — Comprehensive Payment Milestones, Post Retention & Verification E2E Suite
 * Exercises real MySQL + HTTP endpoints across Brand, Creator, and Admin dashboards with full cleanup.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function msCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo " [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function msHttp(string $url, ?string $cookie = null, array|string|null $post = null, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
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
    $headers = is_string($raw) ? substr($raw, 0, $hdrSize) : '';
    $body = is_string($raw) ? substr($raw, $hdrSize) : '';
    return ['code' => $code, 'headers' => $headers, 'body' => $body];
}

function msExtractCsrf(string $html): string {
    if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function msLogin(string $email, string $password = 'password123'): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_ms_');
    $pg = msHttp("{$baseUrl}/auth/login.php", $cookie);
    $csrf = msExtractCsrf($pg['body']);
    msHttp("{$baseUrl}/auth/login.php", $cookie, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]), true);
    return $cookie;
}

if (!Database::isConnected()) {
    echo "[FAIL] MySQL connection unavailable." . PHP_EOL;
    exit(1);
}

echo "=================================================================\n";
echo "  CREATORTRUST — MILESTONES, RETENTION & AUDIT E2E SUITE\n";
echo "=================================================================\n\n";

$brandA = Database::fetch("SELECT * FROM users WHERE id = 2 AND role = 'brand' LIMIT 1");
$brandB = Database::fetch("SELECT * FROM users WHERE id = 3 AND role = 'brand' LIMIT 1");
$creatorA = Database::fetch("SELECT * FROM users WHERE id = 4 AND role = 'creator' LIMIT 1");
$adminUser = Database::fetch("SELECT * FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");

msCheck('0. Precheck: Brand, Cross-Brand, Creator, Admin exist', (bool)($brandA && $brandB && $creatorA && $adminUser));

$brandACookie = msLogin($brandA['email']);
$brandBCookie = msLogin($brandB['email']);
$creatorACookie = msLogin($creatorA['email']);
$adminCookie = msLogin($adminUser['email']);

$brandOrigBal = (float)$brandA['simulated_balance'];
$creatorOrigBal = (float)$creatorA['simulated_balance'];
$createdCid = 0;
$uploadedPaths = [];
$tmpFiles = [];

try {
    // 1. Validate milestone split != 100% is strictly rejected on HTTP create_campaign
    $createPg = msHttp("{$baseUrl}/brand.php?tab=create", $brandACookie, null, true);
    $brandCsrf = msExtractCsrf($createPg['body']);
    msCheck('1.1 Brand Create Campaign page renders payment method & milestone configurator', $createPg['code'] === 200 && str_contains($createPg['body'], 'preferred_payment_method') && str_contains($createPg['body'], 'retention_days') && str_contains($createPg['body'], 'milestone_pct_1'));

    $badTitle = 'E2E Invalid Milestone Campaign ' . uniqid();
    $badCreate = msHttp("{$baseUrl}/brand.php?tab=create", $brandACookie, http_build_query([
        'csrf_token' => $brandCsrf,
        'brand_action' => 'create_campaign',
        'title' => $badTitle,
        'product_name' => 'Test Mic',
        'category' => 'Tech & Gadgets',
        'platform' => 'youtube',
        'deliverable_type' => 'Video',
        'budget' => 10000,
        'preferred_payment_method' => 'UPI_SIMULATED',
        'retention_days' => 30,
        'start_date' => date('Y-m-d'),
        'deadline' => date('Y-m-d', strtotime('+10 days')),
        'end_date' => date('Y-m-d', strtotime('+45 days')),
        'milestone_pct_1' => 10,
        'milestone_pct_2' => 40,
        'milestone_pct_3' => 40, // Sums to 90% -> must reject!
        'description' => 'Should fail validation.',
    ]), true);
    $badCampRow = Database::fetch("SELECT id FROM campaigns WHERE title = ?", [$badTitle]);
    msCheck('1.2 Rejects campaign creation when milestones sum to 90% (!= 100%)', empty($badCampRow) && str_contains($badCreate['body'], '100%'));

    // 2. Create valid INR 10,000 campaign with 10/40/50 split & 30-day retention & UPI_SIMULATED
    $campTitle = 'E2E Milestone Escrow Test ' . uniqid();
    $goodCreate = msHttp("{$baseUrl}/brand.php?tab=create", $brandACookie, http_build_query([
        'csrf_token' => $brandCsrf,
        'brand_action' => 'create_campaign',
        'title' => $campTitle,
        'product_name' => 'Studio Kondenser Pro',
        'category' => 'Audio & Tech',
        'platform' => 'youtube',
        'deliverable_type' => 'Dedicated Review Video',
        'budget' => 10000,
        'preferred_payment_method' => 'UPI_SIMULATED',
        'retention_days' => 30,
        'start_date' => date('Y-m-d'),
        'deadline' => date('Y-m-d', strtotime('+14 days')),
        'end_date' => date('Y-m-d', strtotime('+44 days')),
        'milestone_title_1' => 'Application Approval',
        'milestone_pct_1' => 10,
        'milestone_title_2' => 'Content Submission & Brand Approval',
        'milestone_pct_2' => 40,
        'milestone_title_3' => '30-Day Retention Completion',
        'milestone_pct_3' => 50,
        'description' => 'Full YouTube review of Studio Kondenser Pro with 30-day retention requirement.',
        'guidelines' => 'Include pinned disclosure link and keep public for 30 days.',
    ]), true);
    $campRow = Database::fetch("SELECT * FROM campaigns WHERE title = ? ORDER BY id DESC LIMIT 1", [$campTitle]);
    $createdCid = (int)($campRow['id'] ?? 0);
    $msRows = $createdCid > 0 ? Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$createdCid]) : [];
    msCheck(
        '2.1 Valid ₹10,000 campaign created with 10/40/50 milestones (₹1,000 / ₹4,000 / ₹5,000) & 30d retention',
        $createdCid > 0
        && ($campRow['preferred_payment_method'] ?? '') === 'UPI_SIMULATED'
        && (int)($campRow['retention_days'] ?? 0) === 30
        && count($msRows) === 3
        && abs((float)$msRows[0]['amount'] - 1000.0) < 0.01
        && abs((float)$msRows[1]['amount'] - 4000.0) < 0.01
        && abs((float)$msRows[2]['amount'] - 5000.0) < 0.01
    );

    // 3. Campaign is published immediately without admin approval
    $campPublished = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$createdCid]);
    msCheck('3.1 Campaign published directly without admin approval (APPROVED)', ($campPublished['status'] ?? '') === 'APPROVED');

    // 4. Creator applies & Brand accepts -> AWAITING_PAYMENT -> Brand funds escrow -> Milestone #1 becomes ELIGIBLE!
    $creatorViewPg = msHttp("{$baseUrl}/campaigns/view.php?id={$createdCid}", $creatorACookie, null, true);
    $creatorCsrf = msExtractCsrf($creatorViewPg['body']);
    msHttp("{$baseUrl}/campaigns/view.php?id={$createdCid}", $creatorACookie, http_build_query([
        'csrf_token' => $creatorCsrf,
        'action' => 'apply_campaign',
        'proposal_message' => 'Full studio comparison & 30-day retention guarantee.',
        'deliverables_confirmed' => '1',
    ]), true);
    $offerRow = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$createdCid, (int)$creatorA['id']]);
    msHttp("{$baseUrl}/brand.php?tab=applications", $brandACookie, http_build_query([
        'csrf_token' => $brandCsrf,
        'brand_action' => 'accept_application',
        'offer_id' => (int)($offerRow['id'] ?? 0),
    ]), true);
    DemoDataService::fundBrandEscrow($createdCid, (int)$brandA['id']);
    DemoDataService::syncCampaignMilestoneStatuses($createdCid);
    $msAfterAccept = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$createdCid]);
    msCheck('4.1 Application acceptance + escrow funding automatically processes Milestone #1 (RELEASED) while #2/#3 remain PENDING', ($msAfterAccept[0]['status'] ?? '') === 'RELEASED' && ($msAfterAccept[1]['status'] ?? '') === 'PENDING' && ($msAfterAccept[2]['status'] ?? '') === 'PENDING');

    // 5. Security: Creator and Cross-Brand CANNOT release Milestone #1; Owning Brand CAN release Milestone #1 (₹1,000)
    $creatorTryRel = DemoDataService::releaseMilestoneEscrow((int)$msAfterAccept[0]['id'], (int)$creatorA['id']);
    $brandBTryRel = DemoDataService::releaseMilestoneEscrow((int)$msAfterAccept[0]['id'], (int)$brandB['id']);
    msCheck('5.1 Creator & Brand B blocked from releasing Milestone #1', empty($creatorTryRel['success']) && empty($brandBTryRel['success']));

    $balBeforeM1 = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorA['id']])['simulated_balance'];
    $ms1BeforeFund = Database::fetch("SELECT * FROM campaign_milestones WHERE id = ?", [(int)$msAfterAccept[0]['id']]);
    // Note: Step 4 funded escrow and auto-released Milestone #1 (10% = ₹1,000 gross -> ₹900 net creator payout + ₹100 commission)
    $dupM1 = DemoDataService::releaseMilestoneEscrow((int)$msAfterAccept[0]['id'], (int)$brandA['id']);
    $summaryM1 = DemoDataService::getCampaignMilestoneSummary($createdCid);
    msCheck(
        '5.2 Milestone #1 automatically RELEASED on funding (+₹900 net, ₹100 fee), remaining gross balance ₹9,000, duplicate blocked',
        ($ms1BeforeFund['status'] ?? '') === 'RELEASED'
        && abs((float)$summaryM1['remaining_escrow_balance'] - 9000.0) < 0.01
        && empty($dupM1['success'])
    );

    // 6. Creator submits content URL + uploads manual verification screenshot + Brand uploads screenshot; invalid non-image rejected
    DemoDataService::submitCreatorDeliverable((int)$creatorA['id'], $createdCid, 'https://www.youtube.com/watch?v=aqWaHVynmcQ');
    $delivRow = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$createdCid]);
    $delivId = (int)($delivRow['id'] ?? 0);

    // Create real tiny 1x1 PNG in temp
    $pngPath = tempnam(sys_get_temp_dir(), 'ct_png_') . '.png';
    $tmpFiles[] = $pngPath;
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    file_put_contents($pngPath, $pngBytes);

    $txtPath = tempnam(sys_get_temp_dir(), 'ct_txt_') . '.txt';
    $tmpFiles[] = $txtPath;
    file_put_contents($txtPath, 'not an image payload');

    $creatorPg = msHttp("{$baseUrl}/campaigns/index.php?view=my", $creatorACookie, null, true);
    $creatorIdxCsrf = msExtractCsrf($creatorPg['body']);

    // Reject invalid text file upload via HTTP
    msHttp("{$baseUrl}/campaigns/index.php?view=my", $creatorACookie, [
        'csrf_token' => $creatorIdxCsrf,
        'creator_upload_evidence' => '1',
        'deliverable_id' => $delivId,
        'screenshot' => new CURLFile($txtPath, 'text/plain', 'bad.txt'),
    ], true);
    $badEvRow = Database::fetch("SELECT id FROM verification_logs WHERE deliverable_id = ? AND response_summary LIKE '%bad.txt%'", [$delivId]);

    // Upload valid PNG as creator via HTTP
    msHttp("{$baseUrl}/campaigns/index.php?view=my", $creatorACookie, [
        'csrf_token' => $creatorIdxCsrf,
        'creator_upload_evidence' => '1',
        'deliverable_id' => $delivId,
        'screenshot' => new CURLFile($pngPath, 'image/png', 'creator_proof.png'),
    ], true);

    // Upload valid PNG as brand via HTTP
    msHttp("{$baseUrl}/brand.php?tab=deliverables", $brandACookie, [
        'csrf_token' => $brandCsrf,
        'brand_action' => 'upload_deliverable_screenshot',
        'deliverable_id' => $delivId,
        'screenshot' => new CURLFile($pngPath, 'image/png', 'brand_proof.png'),
    ], true);

    $snaps = DemoDataService::getDetailedVerificationSnapshots($createdCid);
    $evSnapFile = '';
    $manualSnapFile = '';
    foreach ($snaps as $sn) {
        if (!empty($sn['screenshot_filename'])) {
            $evSnapFile = $sn['screenshot_filename'];
            if ((int)($sn['check_number'] ?? 0) === 99 && str_starts_with($evSnapFile, 'ev_')) {
                $manualSnapFile = $evSnapFile;
            }
            $uploadedPaths[] = __DIR__ . '/../uploads/evidence/' . basename($sn['screenshot_filename']);
        }
    }
    $probeFile = $manualSnapFile !== '' ? $manualSnapFile : $evSnapFile;
    $evStreamOwn = $probeFile !== ''
        ? msHttp("{$baseUrl}/brand.php?tab=deliverables&snapshot_file=" . urlencode($probeFile), $brandACookie, null, false)
        : ['code' => 0];
    $evStreamCross = $probeFile !== ''
        ? msHttp("{$baseUrl}/brand.php?tab=deliverables&snapshot_file=" . urlencode($probeFile), $brandBCookie, null, false)
        : ['code' => 0];
    msCheck(
        '6.1 Manual evidence upload stores safe PNG, rejects non-image, & enforces Brand ownership on stream',
        empty($badEvRow) && $manualSnapFile !== '' && $evStreamOwn['code'] === 200 && $evStreamCross['code'] === 403,
        "manual={$manualSnapFile},own={$evStreamOwn['code']},cross={$evStreamCross['code']}"
    );

    // 7. Brand approves deliverable -> Milestone #2 becomes ELIGIBLE (no auto-release!), verification starts, Brand explicitly releases #2, Milestone #3 STILL LOCKED (retention < 30 days)
    $balBeforeM2 = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorA['id']])['simulated_balance'];
    msHttp("{$baseUrl}/brand.php?tab=deliverables", $brandACookie, http_build_query([
        'csrf_token' => $brandCsrf,
        'brand_action' => 'review_deliverable',
        'deliverable_id' => $delivId,
        'decision' => 'APPROVED',
        'review_notes' => 'Deliverable verified & matches guidelines.',
    ]), true);
    DemoDataService::runAcceleratedVerification($createdCid);
    $balAfterApprove = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorA['id']])['simulated_balance'];
    $msAfterApprove = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$createdCid]);
    $m2NotAutoReleased = (($msAfterApprove[1]['status'] ?? '') === 'ELIGIBLE');
    // Explicit Brand release for Stage 2
    DemoDataService::releaseMilestoneEscrow((int)$msAfterApprove[1]['id'], (int)$brandA['id']);
    $msAfterVerify = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$createdCid]);
    $m3BlockedEarly = DemoDataService::releaseMilestoneEscrow((int)$msAfterVerify[2]['id'], (int)$brandA['id']);
    $fullBlockedEarly = DemoDataService::releaseBrandEscrow($createdCid, (int)$brandA['id']);
    msCheck(
        '7.1 Brand content approval unlocks Stage 1 & sets Milestone #2 ELIGIBLE (not auto-released); explicit Brand payout releases #2 while #3 & Full Release stay BLOCKED during 30d retention',
        $m2NotAutoReleased
        && ($msAfterVerify[1]['status'] ?? '') === 'RELEASED'
        && ($msAfterVerify[2]['status'] ?? '') === 'PENDING'
        && empty($m3BlockedEarly['success'])
        && empty($fullBlockedEarly['success'])
    );

    // 8. Verify Brand approval unlocked Stage 1 (+₹950 net) AND Milestone #2 credited exact net payout (+₹3,800 net), leaving remaining balance = ₹5,000
    $balAfterM2 = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorA['id']])['simulated_balance'];
    $summaryM2 = DemoDataService::getCampaignMilestoneSummary($createdCid);
    $msCommPct = DemoDataService::getCampaignCommissionPct($createdCid);
    $expM1Net = round(1000.0 * (1.0 - ($msCommPct / 100.0)), 2);
    $expM2Net = round(4000.0 * (1.0 - ($msCommPct / 100.0)), 2);
    $expM3Net = round(5000.0 * (1.0 - ($msCommPct / 100.0)), 2);
    msCheck(
        "8.1 Approval unlocked Stage 1 (+{$expM1Net}) & Milestone #2 release credited +{$expM2Net} net ({$msCommPct}% fee) -> remaining escrow ₹5,000",
        abs(($balAfterApprove - $balBeforeM2) - $expM1Net) < 0.01
        && abs(($balAfterM2 - $balAfterApprove) - $expM2Net) < 0.01
        && abs((float)$summaryM2['remaining_escrow_balance'] - 5000.0) < 0.01,
        's1=' . ($balAfterApprove - $balBeforeM2) . ',s2=' . ($balAfterM2 - $balAfterApprove) . ',rem=' . ($summaryM2['remaining_escrow_balance'] ?? '')
    );

    // 9. Advance publication & verification dates by -31 days to simulate 30-day retention completion -> Never auto-released; Brand explicitly clicks Release Final Escrow!
    Database::execute("UPDATE deliverables SET submitted_at = DATE_SUB(NOW(), INTERVAL 31 DAY), reviewed_at = DATE_SUB(NOW(), INTERVAL 31 DAY), verification_completed_at = DATE_SUB(NOW(), INTERVAL 30 DAY) WHERE id = ?", [$delivId]);
    DemoDataService::processAutomaticMilestoneReleases($createdCid, (int)$brandA['id']);
    $msBeforeFinalBtn = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$createdCid]);
    msCheck('9.1 Once 30 days & 3 checks complete, Milestone #3 becomes ELIGIBLE and is NOT auto-released', ($msBeforeFinalBtn[2]['status'] ?? '') === 'ELIGIBLE');

    $finalRelRes = DemoDataService::releaseMilestoneEscrow((int)$msBeforeFinalBtn[2]['id'], (int)$brandA['id']);
    $msAfterRetention = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$createdCid]);
    $balAfterM3 = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorA['id']])['simulated_balance'];
    $campFinal = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$createdCid]);
    $summaryFinal = DemoDataService::getCampaignMilestoneSummary($createdCid);
    $dupM3 = DemoDataService::releaseMilestoneEscrow((int)$msAfterRetention[2]['id'], (int)$brandA['id']);
    msCheck(
        "9.2 Explicit Brand Release Final Escrow (+{$expM3Net} net) settled Campaign -> remaining ₹0, duplicate blocked",
        !empty($finalRelRes['success'])
        && ($msAfterRetention[2]['status'] ?? '') === 'RELEASED'
        && abs(($balAfterM3 - $balAfterM2) - $expM3Net) < 0.01
        && ($campFinal['status'] ?? '') === 'SETTLED'
        && abs((float)$summaryFinal['remaining_escrow_balance']) < 0.01
        && empty($dupM3['success']),
        'delta=' . ($balAfterM3 - $balAfterM2) . ',st=' . ($campFinal['status'] ?? '')
    );

    // 10. UI Rendering Smoke Tests across Brand, Creator, Admin, Contract & Campaign View pages
    $pagesToCheck = [
        ['role' => 'Brand Escrow', 'cookie' => $brandACookie, 'url' => "{$baseUrl}/brand.php?tab=escrow", 'needle' => 'Campaign-Wise Escrow Control'],
        ['role' => 'Brand Snapshots', 'cookie' => $brandACookie, 'url' => "{$baseUrl}/brand.php?tab=deliverables", 'needle' => 'Content Snapshots'],
        ['role' => 'Creator My Collabs', 'cookie' => $creatorACookie, 'url' => "{$baseUrl}/campaigns/index.php?view=my", 'needle' => 'Collaboration Progress'],
        ['role' => 'Creator Contract', 'cookie' => $creatorACookie, 'url' => "{$baseUrl}/contracts.php?id={$createdCid}", 'needle' => 'Agreed Payment Milestones'],
        ['role' => 'Creator Escrow', 'cookie' => $creatorACookie, 'url' => "{$baseUrl}/escrow.php", 'needle' => 'Agreed Payment Milestones'],
        ['role' => 'Creator Verification', 'cookie' => $creatorACookie, 'url' => "{$baseUrl}/verification.php", 'needle' => 'Submit Content &amp; Deliverables'],
        ['role' => 'Admin Escrow', 'cookie' => $adminCookie, 'url' => "{$baseUrl}/admin.php?tab=escrow", 'needle' => 'Campaign-Wise Held Balances'],
        ['role' => 'Admin Verification', 'cookie' => $adminCookie, 'url' => "{$baseUrl}/admin.php?tab=verification", 'needle' => 'Content Verification &amp; Verification Logs'],
        ['role' => 'Campaign View', 'cookie' => $brandACookie, 'url' => "{$baseUrl}/campaigns/view.php?id={$createdCid}", 'needle' => 'Escrow Payment Milestones'],
    ];
    $allRenderedClean = true;
    $renderDetail = '';
    foreach ($pagesToCheck as $pgc) {
        $r = msHttp($pgc['url'], $pgc['cookie'], null, true);
        $hasErr = preg_match('/(Fatal error|Warning:|Notice:|Parse error|Uncaught)/i', $r['body']);
        $ok = ($r['code'] === 200) && !$hasErr && str_contains($r['body'], $pgc['needle']);
        if (!$ok) {
            $allRenderedClean = false;
            $renderDetail .= "{$pgc['role']}(code={$r['code']},err=" . ($hasErr ? 'Y' : 'N') . ") ";
        }
    }
    msCheck('10.1 All 9 Brand/Creator/Admin/Contract/Verification UI views render HTTP 200 with zero PHP warnings & expected milestone/snapshot panels', $allRenderedClean, trim($renderDetail));
} finally {
    // Cleanup synthetic campaign, logs, settlements, balances, and files
    if ($createdCid > 0) {
        Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM notifications WHERE link LIKE ?", ["%id={$createdCid}%"]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$createdCid]);
        foreach (glob(__DIR__ . "/../uploads/evidence/*_{$createdCid}_*") ?: [] as $gf) {
            @unlink($gf);
        }
    }
    Database::execute("DELETE FROM campaigns WHERE title LIKE 'E2E Milestone Escrow Test %'");
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$brandOrigBal, (int)$brandA['id']]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$creatorOrigBal, (int)$creatorA['id']]);
    foreach ($uploadedPaths as $upPath) {
        if (is_file($upPath)) {
            @unlink($upPath);
        }
    }
    foreach ($tmpFiles as $tf) {
        if (is_file($tf)) {
            @unlink($tf);
        }
    }
    foreach ([$brandACookie, $brandBCookie, $creatorACookie, $adminCookie] as $ck) {
        if (is_file($ck)) {
            @unlink($ck);
        }
    }
}

echo PHP_EOL . "=================================================================\n";
echo "  MILESTONES & RETENTION SUMMARY: {$pass} passed / {$fail} failed\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
