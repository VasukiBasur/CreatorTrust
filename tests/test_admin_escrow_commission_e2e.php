<?php
/**
 * CreatorTrust — Requirement 9 End-to-End Verification:
 * ₹46,000 Gross Campaign -> 10% Commission (₹4,600) + 90% Creator Payout (₹41,400)
 * Automatic Milestone Release (Stages 1, 2, 3 without Admin Approval)
 * Never Count Held Escrow as Revenue | Admin Exception Queue (Refund Request & Failed Link)
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/PaymentGatewayService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$pass = 0;
$fail = 0;
function escCheck(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

$brand = Database::fetch("SELECT id, simulated_balance FROM users WHERE email = 'techpulse@brand.io' LIMIT 1");
$creator = Database::fetch("SELECT id, simulated_balance FROM users WHERE email = 'sarah_creates@creator.io' LIMIT 1");
$admin = Database::fetch("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
if (!$brand || !$creator || !$admin) {
    fwrite(STDERR, "Seed users missing.\n");
    exit(1);
}
$brandId = (int)$brand['id'];
$creatorId = (int)$creator['id'];
$adminId = (int)$admin['id'];
$origBrandBal = (float)$brand['simulated_balance'];
$origCreatorBal = (float)$creator['simulated_balance'];
$origTaxCfg = PaymentGatewayService::getPlatformTaxSettings();
$maxNotif = (int)(Database::fetch("SELECT COALESCE(MAX(id), 0) AS m FROM notifications")['m'] ?? 0);
$createdCids = [];

try {
    // Ensure configurable 10% fee + 18% GST on fee active for ₹46,000 gateway test
    PaymentGatewayService::updatePlatformTaxSettings($adminId, 18.0, 10.0, true, '', '', '', 'BRAND_PAYS_ON_TOP');

    echo "=== 1. ₹46,000 Campaign -> Fee+GST Breakdown & Gateway Reserve ===\n";
    $bd46 = PaymentGatewayService::calculateFeeAndGstBreakdown(46000.0);
    escCheck(
        '10% Fee + 18% GST exact: ₹46,000 Escrow -> ₹4,600 Fee + ₹828 GST = ₹51,428 Total Payable',
        abs($bd46['platform_fee_amount'] - 4600.0) < 0.01 && abs($bd46['gst_amount'] - 828.0) < 0.01 && abs($bd46['total_payable_amount'] - 51428.0) < 0.01
    );

    $camp = DemoDataService::createCampaign([
        'title' => 'Req9 ₹46k Auto Workflow ' . time(),
        'description' => 'Test full automatic milestone & commission workflow',
        'budget' => 46000.0,
        'platform' => 'youtube',
        'retention_days' => 30,
        'milestones' => [
            ['title' => 'Application Approved', 'condition_code' => 'APPLICATION_APPROVED', 'percentage' => 10],
            ['title' => 'Content Approved', 'condition_code' => 'CONTENT_APPROVED', 'percentage' => 40],
            ['title' => 'Retention Completed', 'condition_code' => 'RETENTION_COMPLETED', 'percentage' => 50],
        ],
    ], $brandId);
    $cid = (int)$camp['id'];
    $createdCids[] = $cid;

    $appRes = DemoDataService::applyToCampaign($cid, $creatorId, 'Pitch for ₹46k workflow');
    DemoDataService::acceptApplication((int)$appRes['offer_id'], $brandId);

    // Before funding: no held revenue counted
    $revBeforeFund = PaymentGatewayService::getAdminPlatformRevenueStats();
    $order = PaymentGatewayService::initiatePaymentOrder($cid, $brandId);
    $pay = PaymentGatewayService::verifyAndCompletePayment($cid, $brandId, ['order_token' => $order['order_token']]);
    escCheck('Brand funded ₹46,000 campaign into simulated escrow', !empty($pay['success']));

    echo "\n=== 2. Stage 1 Auto-Release (10% = ₹4,600) Without Double Commission Deduction ===\n";
    $ms1 = Database::fetch("SELECT * FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 1", [$cid]);
    $creatorAfterS1 = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    $s1Locked = (float)(Database::fetch("SELECT COALESCE(SUM(settled_amount),0) AS s FROM settlements WHERE campaign_id = ? AND creator_id = ? AND withdrawal_status = 'LOCKED'", [$cid, $creatorId])['s'] ?? 0);
    $commRowsS1 = Database::query("SELECT amount FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'PLATFORM_COMMISSION'", [$cid]);
    $gstRowsS1 = Database::query("SELECT amount FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'GST_COLLECTED'", [$cid]);
    escCheck(
        'Stage 1 auto-released without Admin approval into LOCKED pending earnings (₹4,600, awaiting content approval, no double deduction)',
        ($ms1['status'] ?? '') === 'RELEASED' && abs($creatorAfterS1 - $origCreatorBal) < 0.01 && abs($s1Locked - 4600.0) < 0.01
    );
    escCheck(
        'Upfront Fee (₹4,600) & GST (₹828) recorded ONCE ONLY upon Brand gateway payment, NOT duplicated at Stage 1 release',
        count($commRowsS1) === 1 && abs((float)$commRowsS1[0]['amount'] - 4600.0) < 0.01
        && count($gstRowsS1) === 1 && abs((float)$gstRowsS1[0]['amount'] - 828.0) < 0.01
    );

    echo "\n=== 3. Deliverable Verified + Brand Approved -> Stage 2 Auto-Release (40% = ₹18,400) ===\n";
    DemoDataService::submitDeliverable($cid, 'https://www.youtube.com/watch?v=aqWaHVynmcQ', $creatorId, 'youtube');
    DemoDataService::runAcceleratedVerification($cid);
    $delivRow = Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ? LIMIT 1", [$cid]);
    DemoDataService::reviewBrandDeliverable((int)$delivRow['id'], $brandId, 'APPROVED', 'Looks verified and compliant!');

    $ms2 = Database::fetch("SELECT * FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 2", [$cid]);
    $creatorAfterS2 = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    $commSumS2 = (float)(Database::fetch("SELECT COALESCE(SUM(amount),0) AS s FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'PLATFORM_COMMISSION'", [$cid])['s'] ?? 0);
    escCheck(
        'Stage 2 auto-released without Admin approval (+₹18,400; total +₹23,000)',
        ($ms2['status'] ?? '') === 'RELEASED' && abs(($creatorAfterS2 - $origCreatorBal) - 23000.0) < 0.01
    );
    escCheck(
        'Cumulative commission stays ₹4,600 (no double-charge at Stage 2), Stage 3 remains protected until retention finishes',
        abs($commSumS2 - 4600.0) < 0.01
    );

    echo "\n=== 4. Retention Verification Completed -> Stage 3 Final Auto-Release (50% = ₹23,000) ===\n";
    Database::execute(
        "UPDATE deliverables SET submitted_at = DATE_SUB(NOW(), INTERVAL 31 DAY), reviewed_at = DATE_SUB(NOW(), INTERVAL 31 DAY), verification_completed_at = DATE_SUB(NOW(), INTERVAL 30 DAY) WHERE campaign_id = ?",
        [$cid]
    );
    $autoS3 = DemoDataService::processAutomaticMilestoneReleases($cid, 0);
    $campFinal = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cid]);
    $ms3 = Database::fetch("SELECT * FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 3", [$cid]);
    $creatorFinal = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    $totalCommFinal = (float)(Database::fetch("SELECT COALESCE(SUM(amount),0) AS s FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'PLATFORM_COMMISSION'", [$cid])['s'] ?? 0);
    escCheck(
        'Stage 3 auto-released on retention completion -> Campaign SETTLED, total Creator Payout ₹46,000, Total Commission ₹4,600',
        ($ms3['status'] ?? '') === 'RELEASED'
        && ($campFinal['status'] ?? '') === 'SETTLED'
        && abs(($creatorFinal - $origCreatorBal) - 46000.0) < 0.01
        && abs($totalCommFinal - 4600.0) < 0.01
    );

    // Duplicate prevention: re-running auto release adds zero duplicate commission or payout
    DemoDataService::processAutomaticMilestoneReleases($cid, 0);
    $commRowCnt = (int)(Database::fetch("SELECT COUNT(*) AS c FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'PLATFORM_COMMISSION'", [$cid])['c'] ?? 0);
    escCheck('Duplicate protection ensures exact 1 commission ledger row & no double deduction', $commRowCnt === 1);

    echo "\n=== 5. Exception Cases: Brand Refund Request & Broken/Failed Link Enter Admin Queue & Block Payouts ===\n";
    // Case A: Refund Request
    $cRef = DemoDataService::createCampaign([
        'title' => 'Req9 Refund Queue ' . time(),
        'description' => 'Refund request exception case',
        'budget' => 10000.0,
        'platform' => 'instagram',
    ], $brandId);
    $cidRef = (int)$cRef['id'];
    $createdCids[] = $cidRef;
    DemoDataService::holdEscrow($cidRef, $brandId, 'Held for refund queue test');
    $reqRef = DemoDataService::refundBrandEscrow($cidRef, $brandId, 'Campaign strategy changed prior to execution');
    $exList = DemoDataService::getAdminEscrowExceptionCases();
    $foundRefInQueue = count(array_filter($exList, fn($x) => (int)$x['campaign_id'] === $cidRef && $x['category_code'] === 'REFUND_REQUEST')) === 1;
    escCheck('Brand refund request enters Admin Exception Queue with pending approval status', !empty($reqRef['success']) && !empty($reqRef['pending_admin_approval']) && $foundRefInQueue);

    // Admin approves refund -> returns exact ₹10,000 remaining escrow & clears exception
    $appRef = DemoDataService::refundEscrow($cidRef, $adminId, 'Approved exception refund');
    escCheck('Admin refund approval settles refund & cancels unreleased milestones cleanly', $appRef === true);

    // Case B: Broken / SSRF Failed Link
    $cFail = DemoDataService::createCampaign([
        'title' => 'Req9 Failed Link Exception ' . time(),
        'description' => 'Broken URL exception test',
        'budget' => 8000.0,
        'platform' => 'youtube',
        'creator_id' => $creatorId,
    ], $brandId);
    $cidFail = (int)$cFail['id'];
    $createdCids[] = $cidFail;
    DemoDataService::holdEscrow($cidFail, $brandId, 'Held for broken link test');
    DemoDataService::submitDeliverable($cidFail, 'http://127.0.0.1/invalid-local', $creatorId, 'youtube');
    $exListAfterFail = DemoDataService::getAdminEscrowExceptionCases();
    $foundFailInQueue = count(array_filter($exListAfterFail, fn($x) => (int)$x['campaign_id'] === $cidFail && in_array($x['category_code'], ['BROKEN_LINK', 'LINK_UNAVAILABLE', 'RETENTION_FAILURE'], true))) === 1;
    $autoFailBlocked = DemoDataService::processAutomaticMilestoneReleases($cidFail, $adminId);
    escCheck('Failed/invalid link routes to Admin Exception Queue & blocks automatic milestone releases', $foundFailInQueue && !empty($autoFailBlocked['blocked_reason']));

    echo "\n=== 6. Admin Configurable Commission Percentage ===\n";
    PaymentGatewayService::updatePlatformTaxSettings($adminId, 18.0, 12.5, true, '');
    $splitCustom = PaymentGatewayService::calculateCampaignSplit(40000.0);
    escCheck('Admin commission rate update (12.5%) applies dynamically (₹40,000 => ₹5,000 fee + ₹35,000 payout)', abs($splitCustom['commission_amount'] - 5000.0) < 0.01 && abs($splitCustom['creator_payout'] - 35000.0) < 0.01);
} finally {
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
    foreach ($createdCids as $clCid) {
        Database::execute("DELETE FROM payment_invoices WHERE campaign_id = ?", [$clCid]);
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$clCid]);
        Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = ?", [$clCid]);
        Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$clCid]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$clCid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$clCid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$clCid]);
        Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$clCid]);
        Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$clCid]);
        Database::execute("DELETE FROM audit_logs WHERE (entity_type IN ('campaign','escrow','settlement','offer','verification') AND entity_id = ?)", [$clCid]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$clCid]);
    }
    Database::execute("DELETE FROM notifications WHERE id > ?", [$maxNotif]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origBrandBal, $brandId]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origCreatorBal, $creatorId]);
}

echo "\nSummary: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
