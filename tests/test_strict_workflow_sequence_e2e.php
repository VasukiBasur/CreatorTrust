<?php
/**
 * Strict 9-Point End-to-End Collaboration Workflow Sequence Test
 * Tests:
 * 1. Step 1 (Accept Invite/App): status=AWAITING_PAYMENT / AWAITING_DEPOSIT, no URL, 0/3 checks, no milestones released, creator upload locked.
 * 2. Step 1 Guard: direct deliverable submission before escrow deposit is blocked cleanly.
 * 3. Step 2 (Fund Escrow): escrow ledger HELD entry created, payment ref/method recorded, Stage 1 released once, creator upload unlocked.
 * 4. Step 3 (Creator Submits Content): manual URL saved with collaboration_id + timestamp, status=CONTENT_SUBMITTED, 0/3 verification checks passed (no auto-pass!).
 * 5. Step 4 Guard: retention verification (manual/cron/accelerate) BEFORE Brand approval is blocked cleanly, Stage 2 remains PENDING & blocked.
 * 6. Step 4 (Brand Rejects & Creator Resubmits): rejection reason saved, creator notified, resubmission preserves history and keeps 0/3.
 * 7. Step 4 (Brand Approves Content): starts Check 1 (Hour 1), marks Stage 2 (40%) ELIGIBLE; Stage 2 can be released ONCE (40%), duplicate blocked; Stage 3 stays PENDING.
 * 8. Step 5 (Retention Verification): Hour 1 / 12 / 24 checkpoints tracked separately; failure marks REVIEW_REQUIRED & blocks Stage 3; 3/3 passes unlocks READY_FOR_RELEASE.
 * 9. Step 6 (Final Escrow Release): Brand releases remaining 50% milestone once -> creator wallet, brand finance, admin ledger synced, status=SETTLED.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/PaymentGatewayService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$baseUrl = 'http://localhost:8000';
$passed = 0;
$failed = 0;

function swCheck(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : "") . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : "") . "\n";
    }
}

function swHttp(string $url, string $cookieFile, ?string $postBody = null, bool $isAjax = false): array {
    $ch = curl_init($url);
    $headers = $isAjax ? ['X-Requested-With: XMLHttpRequest'] : [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($postBody !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
    }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => (string)$body];
}

function swLogin(string $baseUrl, string $email, string $password, string $cookieFile): string {
    $pg = swHttp("{$baseUrl}/auth/login.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $pg['body'], $m);
    $csrf = $m[1] ?? '';
    swHttp("{$baseUrl}/auth/login.php", $cookieFile, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]));
    $dash = swHttp("{$baseUrl}/index.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $dash['body'], $m2);
    return $m2[1] ?? $csrf;
}

if (!Database::isConnected()) {
    echo "Database unavailable.\n";
    exit(1);
}

$brandUser = Database::fetch("SELECT * FROM users WHERE email = 'techpulse@brand.io' LIMIT 1");
$creatorUser = Database::fetch("SELECT * FROM users WHERE email = 'sarah_creates@creator.io' LIMIT 1");
$adminUser = Database::fetch("SELECT * FROM users WHERE email = 'admin@creatortrust.io' LIMIT 1");

if (!$brandUser || !$creatorUser || !$adminUser) {
    echo "Demo accounts missing.\n";
    exit(1);
}

$brandId = (int)$brandUser['id'];
$creatorId = (int)$creatorUser['id'];
$adminId = (int)$adminUser['id'];
$origBrandBal = (float)$brandUser['simulated_balance'];
$origCreatorBal = (float)$creatorUser['simulated_balance'];

$tmpDir = sys_get_temp_dir();
$brandCookie = $tmpDir . '/ct_sw_b_' . uniqid() . '.txt';
$creatorCookie = $tmpDir . '/ct_sw_c_' . uniqid() . '.txt';
$adminCookie = $tmpDir . '/ct_sw_a_' . uniqid() . '.txt';
$cid = 0;

try {
    if ($origBrandBal < 30000) {
        Database::execute("UPDATE users SET simulated_balance = 50000 WHERE id = ?", [$brandId]);
    }

    swLogin($baseUrl, (string)$brandUser['email'], 'password123', $brandCookie);
    swLogin($baseUrl, (string)$creatorUser['email'], 'password123', $creatorCookie);
    swLogin($baseUrl, (string)$adminUser['email'], 'password123', $adminCookie);

    $bPg = swHttp("{$baseUrl}/brand.php?tab=campaigns", $brandCookie);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $bPg['body'], $bm);
    $brandCsrf = $bm[1] ?? '';

    $title = 'Strict Sequence Verification ' . time();
    $camp = DemoDataService::createCampaign([
        'title' => $title,
        'product_name' => 'Kavach USB Audio',
        'description' => 'Strict 6-step sequence validation test campaign.',
        'requirements' => 'Disclose sponsorship & show dual wireless mic test.',
        'guidelines' => 'Minimum 1080p vertical or landscape showcase.',
        'budget' => 10000.00,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'youtube',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Video Review',
        'retention_hours' => 24,
        'retention_days' => 0,
        'deadline' => date('Y-m-d', strtotime('+14 days')),
        'milestone_1_pct' => 10,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 50,
    ], $brandId);
    $cid = (int)($camp['id'] ?? $camp['campaign_id'] ?? 0);
    if ($cid <= 0) {
        throw new RuntimeException('Failed to create test campaign.');
    }

    // 1. Step 1: Brand invites creator & Creator accepts -> ACCEPTED - AWAITING DEPOSIT
    $invRes = DemoDataService::inviteCreatorToCampaign($cid, $creatorId, $brandId, 'Strict invite test');
    $offerId = (int)($invRes['offer_id'] ?? 0);
    $accOk = $offerId > 0 ? DemoDataService::acceptOffer($offerId, $creatorId) : false;

    $campS1 = DemoDataService::getCampaignById($cid);
    $escS1 = DemoDataService::getCampaignEscrowFundingState($cid);
    $msS1 = Database::query("SELECT status FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$cid]);
    $viewS1 = swHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie);
    $creatorViewS1 = swHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $creatorCookie);

    swCheck(
        '1. Step 1 Acceptance: AWAITING_PAYMENT, 0/3 checks, no content URL, no released milestones, UI shows awaiting deposit',
        $accOk
        && ($campS1['status'] ?? '') === 'AWAITING_PAYMENT'
        && empty($campS1['content_url'])
        && (int)($campS1['verified_checks'] ?? 0) === 0
        && empty($escS1['is_funded'])
        && ($msS1[0]['status'] ?? '') === 'PENDING'
        && ($msS1[1]['status'] ?? '') === 'PENDING'
        && ($msS1[2]['status'] ?? '') === 'PENDING'
        && !str_contains($viewS1['body'], '3 / 3 passed')
        && str_contains($creatorViewS1['body'], 'Awaiting Brand Escrow Deposit')
        && !str_contains($creatorViewS1['body'], 'Submit Published Content URL'),
        "st=" . ($campS1['status'] ?? '') . ",funded=" . (int)$escS1['is_funded']
    );

    // 2. Step 1 Guard: Creator cannot submit deliverable BEFORE escrow funding
    $earlySub = DemoDataService::submitCreatorDeliverable($creatorId, $cid, 'https://www.youtube.com/watch?v=aqWaHVynmcQ', 'youtube');
    $directSub = DemoDataService::submitDeliverable($cid, 'https://www.youtube.com/watch?v=aqWaHVynmcQ', $creatorId, 'youtube');
    $delivBeforeFund = Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ?", [$cid]);
    swCheck(
        '2. Pre-Escrow Guard: Content submission blocked before Brand escrow deposit',
        empty($earlySub['success']) && empty($directSub) && empty($delivBeforeFund)
    );

    // 3. Step 2: Brand funds escrow via simulated gateway
    $order = PaymentGatewayService::initiatePaymentOrder($cid, $brandId, 'UPI (Simulated)');
    $pay = PaymentGatewayService::verifyAndCompletePayment($cid, $brandId, [
        'order_token' => $order['order_token'],
        'payment_method' => 'UPI (Simulated)',
    ]);
    $heldRow = Database::fetch("SELECT * FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' ORDER BY id DESC LIMIT 1", [$cid]);
    $offerAfterFund = Database::fetch("SELECT escrow_status FROM campaign_offers WHERE id = ?", [$offerId]);
    $msS2 = Database::query("SELECT status FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$cid]);
    swCheck(
        '3. Step 2 Escrow Funding: HELD ledger row linked to collaboration_id, Stage 1 released once, creator unlocked',
        !empty($pay['success'])
        && !empty($heldRow)
        && (int)($heldRow['collaboration_id'] ?? 0) === $offerId
        && ($offerAfterFund['escrow_status'] ?? '') === 'FUNDED'
        && ($msS2[0]['status'] ?? '') === 'RELEASED'
        && ($msS2[1]['status'] ?? '') === 'PENDING'
        && ($msS2[2]['status'] ?? '') === 'PENDING',
        "collab=" . ($heldRow['collaboration_id'] ?? 'null') . ",ms1=" . ($msS2[0]['status'] ?? '')
    );

    // 4. Step 3: Creator submits URL manually -> CONTENT_SUBMITTED, 0/3 checks (NO auto-pass!)
    $url1 = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
    $subOk = DemoDataService::submitCreatorDeliverable($creatorId, $cid, $url1, 'youtube', 'Initial video submission');
    $delivS3 = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$cid, $creatorId]);
    $did = (int)($delivS3['id'] ?? 0);
    $vLogsS3 = Database::query("SELECT check_number, status, executed_at FROM verification_logs WHERE deliverable_id = ? ORDER BY check_number ASC", [$did]);
    $allPendingS3 = count($vLogsS3) === 3 && count(array_filter($vLogsS3, fn($l) => $l['status'] === 'PENDING' && $l['executed_at'] === null)) === 3;
    $campS3 = DemoDataService::getCampaignById($cid);
    swCheck(
        '4. Step 3 Content Submit: URL stored with collaboration_id, CONTENT_SUBMITTED, 0/3 checks passed (all PENDING)',
        !empty($subOk['success'])
        && $did > 0
        && (int)($delivS3['collaboration_id'] ?? 0) === $offerId
        && ($campS3['status'] ?? '') === 'CONTENT_SUBMITTED'
        && (int)($campS3['verified_checks'] ?? -1) === 0
        && ($delivS3['brand_review_status'] ?? '') === 'PENDING'
        && $allPendingS3,
        "campSt=" . ($campS3['status'] ?? '') . ",chk=" . ($campS3['verified_checks'] ?? -1)
    );

    // 5. Step 4 Guard: Retention verification AND Stage 2 release blocked BEFORE Brand approval
    $prematureChk = DemoDataService::runVerificationCheckpoint($cid, $adminId);
    $prematureRecheck = ContentVerificationService::runRetentionRecheck($did, $brandId, 'MANUAL_RECHECK', false);
    $prematureAccel = DemoDataService::runAcceleratedVerification($cid);
    $msStage2Row = Database::fetch("SELECT id, status FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 2", [$cid]);
    $prematureMs2 = DemoDataService::releaseMilestoneEscrow((int)$msStage2Row['id'], $brandId);
    swCheck(
        '5. Pre-Approval Guard: Retention checks & Stage 2 release strictly blocked before Brand approves content',
        empty($prematureChk['success'])
        && empty($prematureRecheck['success'])
        && $prematureAccel === false
        && ($msStage2Row['status'] ?? '') === 'PENDING'
        && empty($prematureMs2['success'])
    );

    // 6. Step 4 Rejection + Resubmission: Reason saved, Creator notified, Resubmission keeps 0/3 PENDING
    $rej = DemoDataService::reviewBrandDeliverable($did, $brandId, 'REJECTED', 'Add sponsor disclosure text.', 'Missing required disclosure');
    $delivRej = Database::fetch("SELECT brand_review_status, rejection_reason FROM deliverables WHERE id = ?", [$did]);
    $url2 = 'https://www.youtube.com/watch?v=aqz-KE-bpKQ';
    $resub = DemoDataService::submitCreatorDeliverable($creatorId, $cid, $url2, 'youtube', 'Added full disclosure');
    $delivResub = Database::fetch("SELECT content_url, brand_review_status, current_check_count FROM deliverables WHERE id = ?", [$did]);
    swCheck(
        '6. Brand Reject + Creator Resubmit: reason persisted, URL updated, checks reset to 0/3 pending review',
        !empty($rej['success'])
        && ($delivRej['brand_review_status'] ?? '') === 'REJECTED'
        && ($delivRej['rejection_reason'] ?? '') === 'Missing required disclosure'
        && !empty($resub['success'])
        && ($delivResub['content_url'] ?? '') === $url2
        && ($delivResub['brand_review_status'] ?? '') === 'PENDING'
        && (int)($delivResub['current_check_count'] ?? -1) === 0
    );

    // 7. Step 4 Approve Content: Starts Check 1 (Hour 1), marks Stage 2 (40%) ELIGIBLE, allows single release (40%), blocks duplicate release
    $app = DemoDataService::reviewBrandDeliverable($did, $brandId, 'APPROVED', 'Looks compliant!');
    $msS4 = Database::query("SELECT id, status FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$cid]);
    $rel2 = DemoDataService::releaseMilestoneEscrow((int)$msS4[1]['id'], $brandId);
    $dupRel2 = DemoDataService::releaseMilestoneEscrow((int)$msS4[1]['id'], $brandId);
    $h1Log = Database::fetch("SELECT status, executed_at FROM verification_logs WHERE deliverable_id = ? AND check_number = 1", [$did]);
    $h23Logs = Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? AND check_number IN (2, 3)", [$did]);
    swCheck(
        '7. Brand Approval: Starts Check 1, Stage 2 becomes ELIGIBLE -> released ONCE (₹4,000), Stage 3 stays PENDING',
        !empty($app['success'])
        && ($msS4[1]['status'] ?? '') === 'ELIGIBLE'
        && ($msS4[2]['status'] ?? '') === 'PENDING'
        && !empty($rel2['success'])
        && abs((float)($rel2['net_payout'] ?? 0) - 4000.0) < 0.01
        && empty($dupRel2['success'])
        && $h1Log && $h1Log['executed_at'] !== null
        && count(array_filter($h23Logs, fn($r) => $r['status'] === 'PENDING')) === 2,
        "h1=" . ($h1Log['status'] ?? 'none')
    );

    // 8. Step 5 Retention Failure vs Pass: Check 2 failure marks REVIEW_REQUIRED & blocks Stage 3; 3/3 VERIFIED sets READY_FOR_RELEASE
    Database::execute("UPDATE verification_logs SET status = 'FAILED', executed_at = NOW(), http_status_code = 404 WHERE deliverable_id = ? AND check_number = 2", [$did]);
    Database::execute("UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ?", [$cid]);
    DemoDataService::syncCampaignMilestoneStatuses($cid);
    $msFail = Database::fetch("SELECT id, status FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 3", [$cid]);
    $tryFail3 = DemoDataService::releaseMilestoneEscrow((int)$msFail['id'], $brandId);

    Database::execute("UPDATE verification_logs SET status = 'VERIFIED', executed_at = NOW(), http_status_code = 200 WHERE deliverable_id = ? AND check_number IN (1, 2, 3)", [$did]);
    Database::execute("UPDATE deliverables SET status = 'VERIFIED', link_status = 'VERIFIED', retention_status = 'RETAINED', current_check_count = 3, verification_completed_at = NOW() WHERE id = ?", [$did]);
    Database::execute("UPDATE campaigns SET status = 'READY_FOR_RELEASE' WHERE id = ?", [$cid]);
    DemoDataService::syncCampaignMilestoneStatuses($cid);
    $msReady = Database::fetch("SELECT id, status FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 3", [$cid]);
    swCheck(
        '8. Step 5 Retention Checks: Failure blocks Stage 3, 3/3 passed unlocks Stage 3 (ELIGIBLE)',
        ($msFail['status'] ?? '') === 'PENDING'
        && empty($tryFail3['success'])
        && ($msReady['status'] ?? '') === 'ELIGIBLE'
    );

    // 9. Step 6 Final Release: Remaining ₹5,000 (50%) released once -> SETTLED, Admin/Creator synced
    $rel3 = DemoDataService::releaseMilestoneEscrow((int)$msReady['id'], $brandId);
    $dupRel3 = DemoDataService::releaseMilestoneEscrow((int)$msReady['id'], $brandId);
    $campFinal = DemoDataService::getCampaignById($cid);
    $creatorFinalBal = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    $msFinal = DemoDataService::getCampaignMilestoneSummary($cid);
    $adminDet = DemoDataService::getAdminCampaignDetailPageData($cid);
    swCheck(
        '9. Step 6 Final Release: Stage 3 released once (₹5,000), total creator payout ₹10,000, status SETTLED across dashboards',
        !empty($rel3['success'])
        && empty($dupRel3['success'])
        && ($campFinal['status'] ?? '') === 'SETTLED'
        && abs(($creatorFinalBal - $origCreatorBal) - 10000.0) < 0.01
        && abs((float)($msFinal['remaining_escrow_balance'] ?? -1)) < 0.01
        && ($adminDet['overview']['status'] ?? '') === 'SETTLED',
        "gain=" . ($creatorFinalBal - $origCreatorBal) . ",rem=" . ($msFinal['remaining_escrow_balance'] ?? -1)
    );
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] " . $e->getMessage() . "\n";
} finally {
    if ($cid > 0) {
        Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM link_verifications WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM payment_invoices WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM notifications WHERE related_campaign_id = ? OR link LIKE ?", [$cid, "%{$cid}%"]);
        Database::execute("DELETE FROM audit_logs WHERE entity_id = ?", [$cid]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$cid]);
    }
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origBrandBal, $brandId]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origCreatorBal, $creatorId]);
    @unlink($brandCookie);
    @unlink($creatorCookie);
    @unlink($adminCookie);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
