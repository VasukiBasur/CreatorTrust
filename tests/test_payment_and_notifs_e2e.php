<?php
/**
 * E2E Verification: Direct Campaign Publishing + Awaiting Payment + Payment Gateway + Milestone Escrow + Clean Notifications
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/PaymentGatewayService.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] Database not connected.\n");
    exit(1);
}

$pdo = Database::getConnection();
$pass = 0;
$fail = 0;

function assertTrue(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}\n";
    }
}

$createdCampaignIds = [];
$createdNotifIds = [];
$brandId = 2;    // techpulse@brand.io
$creatorId = 4;  // sarah_creates@creator.io
$adminId = 1;    // admin@creatortrust.io

// Snapshot notification & wallet baselines
$origBrandWallet = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? 0);
$origTaxCfg = PaymentGatewayService::getPlatformTaxSettings();
$origCreatorWallet = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'] ?? 0);
$origBrandNotifMax = (int)(Database::fetch("SELECT COALESCE(MAX(id),0) AS m FROM notifications")['m'] ?? 0);

try {
    // Ensure initial prototype tax settings (5% Platform Service Fee, 18% GST on Fee, GST details unconfigured)
    PaymentGatewayService::updatePlatformTaxSettings($adminId, 18.0, 5.0, true, '', '', '', 'BRAND_PAYS_ON_TOP');

    echo "=== 1. Direct Campaign Publish (No Admin Approval) & Milestone Validation ===\n";
    $badMs = DemoDataService::validateAndBuildMilestones([
        1 => ['percentage' => 10, 'title' => 'Stage 1'],
        2 => ['percentage' => 40, 'title' => 'Stage 2'],
        3 => ['percentage' => 40, 'title' => 'Stage 3'], // 90% != 100%
    ], 12000);
    assertTrue(empty($badMs['success']), 'Rejects milestone split that does not equal 100%');

    $campTitle = 'E2E Direct Publish Audio Campaign ' . time();
    $resCamp = DemoDataService::createCampaign([
        'title' => $campTitle,
        'description' => 'Testing immediate publish + payment gateway + 10/50/40 milestone escrow with 5% Fee + 18% GST',
        'category' => 'Audio',
        'budget' => 12000,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'youtube',
        'deliverable_type' => 'Dedicated Review Video',
        'retention_days' => 15,
        'deadline' => date('Y-m-d', strtotime('+20 days')),
        'milestones' => [
            1 => ['percentage' => 10, 'title' => 'Application Confirmation & Escrow Funded', 'condition_code' => 'APPLICATION_APPROVED'],
            2 => ['percentage' => 50, 'title' => 'Retention Checkpoint', 'condition_code' => 'CONTENT_APPROVED'],
            3 => ['percentage' => 40, 'title' => 'Final Verification Complete', 'condition_code' => 'RETENTION_COMPLETED'],
        ],
    ], $brandId);
    $cid = (int)($resCamp['id'] ?? 0);
    assertTrue($cid > 0, 'Campaign created directly without admin approval');
    $createdCampaignIds[] = $cid;

    $campRow = DemoDataService::getCampaignById($cid);
    assertTrue(($campRow['status'] ?? '') === 'APPROVED', 'Newly created campaign is immediately APPROVED / Published');

    $allPublic = DemoDataService::getCampaigns();
    $visibleInCreatorDiscover = count(array_filter($allPublic, fn($c) => (int)$c['id'] === $cid && ($c['status'] ?? '') === 'APPROVED' && empty($c['selected_creator_id']))) === 1;
    assertTrue($visibleInCreatorDiscover, 'New campaign is immediately visible in Creator Discover Campaigns');

    // Verify NO premature HELD escrow deposit exists upon creation
    $prematureEscrow = Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD'", [$cid]);
    assertTrue($prematureEscrow === null, 'No premature HELD escrow deposit exists before creator acceptance & payment');

    echo "\n=== 2. Creator Application -> Brand Accept -> AWAITING_PAYMENT ===\n";
    $appRes = DemoDataService::applyToCampaign($cid, $creatorId, 'Excited to review your audio gear on YouTube!', 12000);
    assertTrue(!empty($appRes['success']) && (int)($appRes['offer_id'] ?? 0) > 0, 'Creator applied to directly published campaign');
    $offerId = (int)$appRes['offer_id'];

    // Verify Creator did NOT receive redundant self-notification
    $creatorSelfNotif = Database::fetch("SELECT id FROM notifications WHERE user_id = ? AND id > ? AND title = 'Application Submitted'", [$creatorId, $origBrandNotifMax]);
    assertTrue($creatorSelfNotif === null, 'No noisy self-notification sent to Creator on application submit');

    // Brand accepts application -> enters AWAITING_PAYMENT
    $accRes = DemoDataService::acceptApplication($offerId, $brandId);
    assertTrue(!empty($accRes['success']), 'Brand accepted creator application');
    $campAfterAccept = DemoDataService::getCampaignById($cid);
    assertTrue(($campAfterAccept['status'] ?? '') === 'AWAITING_PAYMENT', 'Accepted collaboration moves to AWAITING_PAYMENT');
    assertTrue((int)($campAfterAccept['selected_creator_id'] ?? 0) === $creatorId, 'Selected creator assigned to collaboration');

    // Creator must be blocked from submitting deliverable before Brand funds escrow
    $blockedSub = DemoDataService::submitCreatorDeliverable($creatorId, $cid, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube');
    assertTrue(empty($blockedSub['success']), 'Creator cannot submit deliverables while collaboration is AWAITING_PAYMENT');

    echo "\n=== 3. Payment Gateway Initiation, 5% Fee + 18% GST Breakdown, Tamper Guard & Server Verification ===\n";
    $initOrder = PaymentGatewayService::initiatePaymentOrder($cid, $brandId);
    assertTrue(!empty($initOrder['success']) && !empty($initOrder['order_token']), 'Brand initiated escrow payment order');
    assertTrue(($initOrder['campaign_title'] ?? '') === $campTitle, 'Order details show correct campaign name');
    assertTrue(abs((float)($initOrder['collaboration_amount'] ?? 0) - 12000.0) < 0.01, 'Creator escrow allocation equals ₹12,000');
    assertTrue(abs((float)($initOrder['platform_fee_pct'] ?? 0) - 5.0) < 0.01 && abs((float)($initOrder['platform_fee_amount'] ?? 0) - 600.0) < 0.01, 'Platform service fee (5%) calculated accurately as ₹600');
    assertTrue(abs((float)($initOrder['gst_rate_pct'] ?? 0) - 18.0) < 0.01 && abs((float)($initOrder['gst_amount'] ?? 0) - 108.0) < 0.01, 'GST on platform service fee (18%) calculated accurately as ₹108');
    assertTrue(abs((float)($initOrder['total_payable_amount'] ?? 0) - 12708.0) < 0.01, 'Total Brand payable equals ₹12,708 (₹12,000 + ₹600 + ₹108)');
    assertTrue(abs((float)($initOrder['creator_net_payout'] ?? 0) - 12000.0) < 0.01, 'Creator agreed payout stays strictly ₹12,000 (charges paid by Brand on top)');
    assertTrue(empty($initOrder['gst_configured']) && ($initOrder['gstin_number'] ?? '') === '' && ($initOrder['platform_legal_name'] ?? '') === '', 'Unconfigured tax/GST details remain empty rather than fabricated');
    assertTrue(str_contains((string)($initOrder['payment_method_label'] ?? ''), 'Demo Payment'), 'Demo Payment Mode clearly labelled when Razorpay env keys unset');

    // Simulate Payment Failure
    $failVerify = PaymentGatewayService::verifyAndCompletePayment($cid, $brandId, [
        'order_token' => $initOrder['order_token'],
        'simulate_fail' => '1',
        'failure_reason' => 'E2E simulated gateway decline',
    ]);
    assertTrue(empty($failVerify['success']) && !empty($failVerify['payment_failed']), 'Simulated payment failure returns clean failure response');
    $failedTx = Database::fetch("SELECT transaction_type, status FROM escrow_transactions WHERE campaign_id = ? AND status = 'FAILED' ORDER BY id DESC LIMIT 1", [$cid]);
    assertTrue($failedTx && $failedTx['transaction_type'] === 'PAYMENT_FAILED', 'FAILED payment recorded in escrow_transactions ledger');
    $campAfterFail = DemoDataService::getCampaignById($cid);
    assertTrue(($campAfterFail['status'] ?? '') === 'AWAITING_PAYMENT', 'Campaign remains AWAITING_PAYMENT after failed payment');

    // Re-attempt verifying the already failed order must fail
    $reuseFail = PaymentGatewayService::verifyAndCompletePayment($cid, $brandId, [
        'order_token' => $initOrder['order_token'],
    ]);
    assertTrue(empty($reuseFail['success']), 'Cannot verify an already FAILED payment order token');

    // Initiate fresh order, test tamper guard, then verify success
    $initOrder2 = PaymentGatewayService::initiatePaymentOrder($cid, $brandId);
    assertTrue(!empty($initOrder2['success']), 'Fresh payment order initiated after failure');
    $tamperVerify = PaymentGatewayService::verifyAndCompletePayment($cid, $brandId, [
        'order_token' => $initOrder2['order_token'],
        'payment_method' => 'UPI',
        'client_total_payable' => '12000.00',
    ]);
    assertTrue(empty($tamperVerify['success']), 'Server rejects client_total_payable tamper mismatch (₹12,000 vs ₹12,708)');

    $okVerify = PaymentGatewayService::verifyAndCompletePayment($cid, $brandId, [
        'order_token' => $initOrder2['order_token'],
        'payment_method' => 'UPI',
        'client_total_payable' => '12708.00',
    ]);
    assertTrue(!empty($okVerify['success']) && ($okVerify['payment_status'] ?? '') === 'HELD', 'Server verification succeeded & moved escrow to HELD');

    $brandAfterPay = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? 0);
    assertTrue(abs(($origBrandWallet - $brandAfterPay) - 12708.0) < 0.01, 'Brand wallet debited exact total payable ₹12,708.00');

    $campAfterPay = DemoDataService::getCampaignById($cid);
    assertTrue(($campAfterPay['status'] ?? '') === 'FUNDS_HELD', 'Collaboration status moved to FUNDS_HELD after verified payment');

    $heldTx = Database::fetch("SELECT id, transaction_type, status, amount, payment_mode FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1", [$cid]);
    assertTrue($heldTx && $heldTx['transaction_type'] === 'DEPOSIT_SIMULATED' && abs((float)$heldTx['amount'] - 12000.0) < 0.01, 'DEPOSIT_SIMULATED HELD row recorded for ₹12,000 creator escrow');

    $creatorFundNotif = Database::fetch("SELECT title, message FROM notifications WHERE user_id = ? AND id > ? AND title LIKE '%Escrow%' ORDER BY id DESC LIMIT 1", [$creatorId, $origBrandNotifMax]);
    assertTrue($creatorFundNotif && str_contains((string)$creatorFundNotif['message'], '12,000') && !str_contains((string)$creatorFundNotif['message'], '12,708'), 'Creator notification strictly reflects ₹12,000 escrow without exposing Brand platform/GST surcharge');

    // Duplicate payment attempt must be blocked
    $dupInit = PaymentGatewayService::initiatePaymentOrder($cid, $brandId);
    assertTrue(empty($dupInit['success']), 'Duplicate payment initiation blocked once escrow is already funded');

    echo "\n=== 4. Creator Submission Unlocked & Automatic Stage 1 Milestone Release (10/50/40 without double deduction) ===\n";
    // Verify Creator eligible list now includes this campaign
    $elig = DemoDataService::getCreatorEligibleDeliverableCampaigns($creatorId);
    $foundElig = count(array_filter($elig, fn($e) => (int)$e['id'] === $cid)) === 1;
    assertTrue($foundElig, 'Funded campaign now appears in Creator deliverable submission dropdown');

    $msSummary = DemoDataService::getCampaignMilestoneSummary($cid);
    $msList = $msSummary['milestones'] ?? [];
    assertTrue(count($msList) === 3, 'Three milestones created (10%, 50%, 40%)');
    assertTrue(($msList[0]['status'] ?? '') === 'RELEASED' && abs((float)$msList[0]['amount'] - 1200.0) < 0.01, 'Stage 1 (10% = ₹1,200) automatically RELEASED upon funding');
    assertTrue(($msList[1]['status'] ?? '') === 'PENDING' && abs((float)$msList[1]['amount'] - 6000.0) < 0.01, 'Stage 2 (50% = ₹6,000) remains PENDING');
    assertTrue(($msList[2]['status'] ?? '') === 'PENDING' && abs((float)$msList[2]['amount'] - 4800.0) < 0.01, 'Stage 3 (40% = ₹4,800) remains PENDING');

    // Duplicate Stage 1 release blocked
    $dupRel1 = DemoDataService::releaseMilestoneEscrow((int)$msList[0]['id'], $brandId);
    assertTrue(empty($dupRel1['success']), 'Duplicate Stage 1 milestone release rejected');

    // Premature Stage 2 release blocked before retention & content approval
    $preRel2 = DemoDataService::releaseMilestoneEscrow((int)$msList[1]['id'], $brandId);
    assertTrue(empty($preRel2['success']), 'Premature Stage 2 (50%) release blocked prior to content approval & retention');

    $newCreatorWallet = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'] ?? 0);
    $s1LockedSum = (float)(Database::fetch("SELECT COALESCE(SUM(settled_amount), 0) AS s FROM settlements WHERE campaign_id = ? AND creator_id = ? AND withdrawal_status = 'LOCKED'", [$cid, $creatorId])['s'] ?? 0);
    assertTrue(abs($newCreatorWallet - $origCreatorWallet) < 0.01 && abs($s1LockedSum - 1200.0) < 0.01, 'Creator Stage 1 payout (₹1,200) recorded in LOCKED pending earnings without prematurely entering withdrawable balance before Brand content approval');

    echo "\n=== 5. Cross-Dashboard Escrow & Admin Monitoring Sync ===\n";
    $brandEsc = DemoDataService::getBrandEscrowData($brandId, 'all');
    $brandCard = null;
    foreach ($brandEsc['campaign_escrows'] as $ce) {
        if ((int)$ce['id'] === $cid) { $brandCard = $ce; break; }
    }
    assertTrue($brandCard !== null && abs((float)$brandCard['released_amount'] - 1200.0) < 0.01 && abs((float)$brandCard['remaining_escrow_balance'] - 10800.0) < 0.01, 'Brand escrow card shows ₹1,200 released & ₹10,800 remaining');

    $cidTxs = DemoDataService::getEscrowTransactions($cid);
    $txStatuses = array_map(fn($t) => $t['status'], $cidTxs);
    assertTrue(in_array('INITIATED', $txStatuses, true) && in_array('FAILED', $txStatuses, true) && in_array('HELD', $txStatuses, true) && in_array('RELEASED', $txStatuses, true), 'Admin transaction ledger shows INITIATED, FAILED, HELD, and RELEASED entries');

    // Admin suspend intervention still works
    $suspOk = DemoDataService::updateCampaignStatus($cid, 'REVIEW_REQUIRED');
    assertTrue($suspOk === true && (DemoDataService::getCampaignById($cid)['status'] ?? '') === 'REVIEW_REQUIRED', 'Admin retains ability to suspend campaign to REVIEW_REQUIRED');

    echo "\n=== 6. Notification Event Quality, Deduplication & Dismiss ===\n";
    $newNotifs = Database::query("SELECT id, user_id, title, type FROM notifications WHERE id > ?", [$origBrandNotifMax]);
    assertTrue(count($newNotifs) > 0 && count($newNotifs) <= 12, 'Notification count generated for full lifecycle is concise and realistic (' . count($newNotifs) . ' rows)');

    $dupNotifPayload = [
        'user_id' => $brandId,
        'title' => 'Escrow Successfully Funded',
        'message' => 'Duplicate spam check for campaign #' . $cid,
        'type' => 'escrow',
        'link' => 'brand.php?tab=escrow',
    ];
    DemoDataService::addNotification($dupNotifPayload);
    $beforeCount = DemoDataService::getUnreadNotificationCount($brandId);
    DemoDataService::addNotification($dupNotifPayload);
    $afterCount = DemoDataService::getUnreadNotificationCount($brandId);
    assertTrue($afterCount === $beforeCount, 'Notification deduplication prevents repeated notification within window');

    $latestHeader = DemoDataService::getLatestHeaderNotifications($brandId, 6);
    assertTrue(is_array($latestHeader) && count($latestHeader) <= 6, 'Header notification helper returns compact list (<= 6 items)');
    if (!empty($newNotifs)) {
        $disId = (int)$newNotifs[0]['id'];
        $disOwner = (int)$newNotifs[0]['user_id'];
        $disOk = DemoDataService::dismissNotification($disId, $disOwner);
        $gone = Database::fetch("SELECT id FROM notifications WHERE id = ?", [$disId]);
        assertTrue($disOk && $gone === null, 'Dismissing a notification deletes it from MySQL');
    }

    echo "\n=== 7. Upfront Fee + GST Ledger, Configurable Rate Snapshot Isolation, Invoices & Refund Reversal ===\n";
    $commRow = Database::fetch("SELECT * FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'PLATFORM_COMMISSION'", [$cid]);
    $gstRow = Database::fetch("SELECT * FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'GST_COLLECTED'", [$cid]);
    $invRow = PaymentGatewayService::getPaymentInvoice($cid);
    assertTrue($commRow && abs((float)$commRow['amount'] - 600.0) < 0.01 && (int)$commRow['is_demo'] === 1, 'Separate PLATFORM_COMMISSION ledger row recorded for ₹600.00 upfront fee');
    assertTrue($gstRow && abs((float)$gstRow['amount'] - 108.0) < 0.01 && (int)$gstRow['is_demo'] === 1, 'Separate GST_COLLECTED ledger row recorded for ₹108.00 GST on platform fee');
    assertTrue(
        $invRow && abs((float)$invRow['collaboration_amount'] - 12000.0) < 0.01
        && abs((float)$invRow['platform_fee_pct'] - 5.0) < 0.01
        && abs((float)$invRow['platform_fee_amount'] - 600.0) < 0.01
        && abs((float)$invRow['gst_rate_pct'] - 18.0) < 0.01
        && abs((float)$invRow['gst_amount'] - 108.0) < 0.01
        && abs((float)$invRow['total_payable_amount'] - 12708.0) < 0.01
        && (string)($invRow['gstin_number'] ?? '') === ''
        && (string)($invRow['fee_calc_mode'] ?? '') === 'BRAND_PAYS_ON_TOP'
        && !empty($invRow['is_demo']),
        'Generated payment invoice snapshot matches ₹12,000 + ₹600 (5%) + ₹108 (18%) = ₹12,708 with blank unconfigured GSTIN'
    );

    // Admin updates configurable fee %, GST %, and tax details — must affect ONLY future calculations, NEVER overwrite past invoices
    $goodFeeUpdate = PaymentGatewayService::updatePlatformTaxSettings($adminId, 18.0, 8.0, true, '29ABCDE1234F1Z5', 'CreatorTrust Demo Pvt Ltd', 'Bengaluru, Karnataka', 'BRAND_PAYS_ON_TOP');
    $newBreakdown = PaymentGatewayService::calculateFeeAndGstBreakdown(12000.0);
    $invAfterRateChange = PaymentGatewayService::getPaymentInvoice($cid);
    assertTrue(
        !empty($goodFeeUpdate['success'])
        && abs($newBreakdown['platform_fee_amount'] - 960.0) < 0.01
        && abs($newBreakdown['gst_amount'] - 172.80) < 0.01
        && abs($newBreakdown['total_payable_amount'] - 13132.80) < 0.01
        && !empty($newBreakdown['gst_configured']),
        'Admin configurable fee (8%) & billing settings apply cleanly to future calculations (₹13,132.80)'
    );
    assertTrue(
        $invAfterRateChange && abs((float)$invAfterRateChange['platform_fee_pct'] - 5.0) < 0.01 && abs((float)$invAfterRateChange['total_payable_amount'] - 12708.0) < 0.01 && ($invAfterRateChange['gstin_number'] ?? '') === '',
        'Existing completed invoice snapshot preserved untouched after Admin rate & billing update'
    );
    // Restore prototype 5% / 18% settings cleanly before refund check
    PaymentGatewayService::updatePlatformTaxSettings(
        $adminId,
        (float)$origTaxCfg['gst_rate_pct'],
        (float)$origTaxCfg['platform_fee_pct'],
        !empty($origTaxCfg['gst_demo_mode']),
        (string)($origTaxCfg['gstin_number'] ?? ''),
        (string)($origTaxCfg['platform_legal_name'] ?? ''),
        (string)($origTaxCfg['platform_billing_address'] ?? ''),
        (string)($origTaxCfg['fee_calc_mode'] ?? 'BRAND_PAYS_ON_TOP')
    );

    // Admin approves refund of remaining ₹10,800 (90% of ₹12,000) -> proportional reversal of 90% fee (₹540) + 90% GST (₹97.20)
    $revBefore = PaymentGatewayService::getAdminPlatformRevenueStats();
    $refOk = DemoDataService::refundEscrow($cid, $adminId, 'E2E refund approval test');
    assertTrue($refOk === true, 'Remaining ₹10,800 held escrow refunded cleanly by Admin');
    $revCommRows = Database::query("SELECT * FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'COMMISSION_REVERSED'", [$cid]);
    $revGstRows = Database::query("SELECT * FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'GST_REVERSED'", [$cid]);
    $refundTx = Database::fetch("SELECT amount FROM escrow_transactions WHERE campaign_id = ? AND transaction_type = 'REFUND_SIMULATED' LIMIT 1", [$cid]);
    assertTrue($refundTx && abs((float)$refundTx['amount'] - 10800.0) < 0.01, 'Refund transaction strictly capped at remaining held escrow (₹10,800)');
    assertTrue(count($revCommRows) === 1 && abs((float)$revCommRows[0]['amount'] - 540.0) < 0.01, 'Refund records single proportional COMMISSION_REVERSED entry (₹540)');
    assertTrue(count($revGstRows) === 1 && abs((float)$revGstRows[0]['amount'] - 97.20) < 0.01, 'Refund records single proportional GST_REVERSED entry (₹97.20)');

    $revAfter = PaymentGatewayService::getAdminPlatformRevenueStats();
    assertTrue(
        abs((float)$revAfter['net_platform_commission'] - ((float)$revBefore['net_platform_commission'] - 540.0)) < 0.01
        && abs((float)$revAfter['total_gst_payable'] - ((float)$revBefore['total_gst_payable'] - 97.20)) < 0.01,
        'Admin Platform Revenue stats synchronize both commission (-₹540) & GST (-₹97.20) reversals cleanly'
    );
} finally {
    echo "\n=== Cleanup E2E Test Artifacts ===\n";
    PaymentGatewayService::updatePlatformTaxSettings(
        $adminId,
        (float)$origTaxCfg['gst_rate_pct'],
        (float)$origTaxCfg['platform_fee_pct'],
        !empty($origTaxCfg['gst_demo_mode']),
        (string)($origTaxCfg['gstin_number'] ?? ''),
        (string)($origTaxCfg['platform_legal_name'] ?? ''),
        (string)($origTaxCfg['platform_billing_address'] ?? ''),
        (string)($origTaxCfg['fee_calc_mode'] ?? 'BRAND_PAYS_ON_TOP')
    );
    foreach ($createdCampaignIds as $cleanCid) {
        Database::execute("DELETE FROM payment_invoices WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM audit_logs WHERE (entity_type IN ('campaign','escrow','settlement','offer') AND entity_id = ?)", [$cleanCid]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$cleanCid]);
    }
    Database::execute("DELETE FROM notifications WHERE id > ?", [$origBrandNotifMax]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origCreatorWallet, $creatorId]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origBrandWallet, $brandId]);
    echo "Cleanup complete.\n";
}

echo "\nSummary: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
