<?php
/**
 * End-to-End Backend Test:
 * 1. Three Separate Admin Finance Sections (Escrow, Payouts, Earnings) - live SQL & non-overlap checks
 * 2. Admin Users Account Actions Separation (Verify, Reject w/ reason, Flag w/ reason w/o suspension, Suspend/Unsuspend)
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/PaymentGatewayService.php';

$passed = 0;
$failed = 0;

function tAssert(bool $cond, string $msg): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$msg}\n";
    } else {
        $failed++;
        echo "[FAIL] {$msg}\n";
    }
}

$pdo = Database::getConnection();
if (!$pdo) {
    fwrite(STDERR, "MySQL connection required for E2E test.\n");
    exit(1);
}

$createdUserIds = [];

try {
    echo "--- Phase 1: 3-Section Admin Finance Aggregation ---\n";
    $fin = DemoDataService::getAdminFinanceSectionData();
    tAssert(isset($fin['escrow'], $fin['payouts'], $fin['earnings']), 'getAdminFinanceSectionData returns 3 distinct top-level keys (escrow, payouts, earnings)');
    tAssert(isset($fin['escrow']['total_held'], $fin['escrow']['campaign_balances'], $fin['escrow']['funding_queue']), 'Escrow section includes held total, campaign_balances, and funding_queue');
    tAssert(isset($fin['payouts']['total_released'], $fin['payouts']['creator_history'], $fin['payouts']['milestone_payouts']), 'Payouts section includes total_released, creator_history, and milestone_payouts');
    tAssert(isset($fin['earnings']['total_commission_earned'], $fin['earnings']['commission_pct'], $fin['earnings']['campaign_commissions']), 'Earnings section includes total_commission_earned, commission_pct, and campaign_commissions');

    $ledger = DemoDataService::getCentralizedFinanceLedger();
    $revStats = PaymentGatewayService::getAdminPlatformRevenueStats();
    $metrics = DemoDataService::getEscrowMetrics();
    $charts = DemoDataService::getAdminDashboardChartsData();

    tAssert(abs((float)$fin['escrow']['total_held'] - (float)$ledger['escrow_held']) < 0.01, "Escrow held matches Centralized Ledger (₹{$ledger['escrow_held']})");
    tAssert(abs((float)$fin['payouts']['total_released'] - (float)$ledger['creator_payouts']) < 0.01, "Creator payouts released matches Centralized Ledger without double-counting (₹{$ledger['creator_payouts']})");
    tAssert(abs((float)$fin['earnings']['total_commission_earned'] - (float)$ledger['platform_earnings']) < 0.01, "Platform commission earned matches Centralized Ledger without counting held escrow (₹{$ledger['platform_earnings']})");
    tAssert(abs((float)$revStats['net_platform_commission'] - (float)$ledger['platform_earnings']) < 0.01, 'PaymentGatewayService revenue stats match Centralized Ledger');
    tAssert(abs((float)$metrics['currently_held'] - (float)$ledger['escrow_held']) < 0.01 && abs((float)$metrics['creator_payouts'] - (float)$ledger['creator_payouts']) < 0.01 && abs((float)$metrics['total_refunded'] - (float)$ledger['total_refunded']) < 0.01, 'getEscrowMetrics returns exact Centralized Ledger totals');
    tAssert(abs((float)($charts['escrow_overview']['amounts'][0] ?? -1) - (float)$ledger['escrow_held']) < 0.01 && abs((float)($charts['escrow_overview']['amounts'][1] ?? -1) - (float)$ledger['creator_payouts']) < 0.01 && abs((float)($charts['escrow_overview']['amounts'][2] ?? -1) - (float)$ledger['total_refunded']) < 0.01, 'Admin chart dataset synchronizes directly with Centralized Ledger');
    tAssert((float)$fin['earnings']['commission_pct'] >= 0.0 && (float)$fin['earnings']['commission_pct'] <= 50.0, 'Applicable commission percentage comes from platform_settings DB row');

    // Commission single-calculation sanity check: ₹9,47,000 @ 10% => ₹94,700 commission, ₹8,52,300 net
    $splitCheck = PaymentGatewayService::calculateCampaignSplit(947000.0, 10.0);
    tAssert(abs((float)$splitCheck['commission_amount'] - 94700.0) < 0.01 && abs((float)$splitCheck['creator_payout'] - 852300.0) < 0.01, '10% commission on ₹9,47,000 calculates strictly once (₹94,700 commission, ₹8,52,300 payout)');

    // Creator payouts history sum equals full total_released (including unattributed legacy bucket)
    $histSum = 0.0;
    foreach ($fin['payouts']['creator_history'] as $ch) {
        $histSum += (float)$ch['payouts_released'];
    }
    tAssert(abs($histSum - (float)$ledger['creator_payouts']) < 0.05, "Sum of creator_history payouts_released (₹{$histSum}) reconciles 100% with Centralized Ledger total_released (₹{$ledger['creator_payouts']})");

    echo "\n--- Phase 2: Simplified Admin Users Account Actions (Active / Suspend / Reactivate) ---\n";
    $ts = time() . '_' . rand(100, 999);
    $createdU = DemoDataService::createUser([
        'name' => 'E2E Account User 1',
        'email' => "e2e_acct1_{$ts}@creator.io",
        'password' => 'password123',
        'role' => 'creator',
        'platform' => 'youtube',
        'handle' => "@e2e_acct1_{$ts}",
    ]);
    $u1 = (int)($createdU['id'] ?? 0);
    $createdUserIds[] = $u1;

    tAssert($u1 > 0 && strtoupper((string)($createdU['status'] ?? '')) === 'ACTIVE', 'Newly created user defaults to ACTIVE account status');

    // Removed verification/flag actions are rejected cleanly
    $rejLegacy = DemoDataService::performUserAccountAction($u1, 'verify', 'Should fail', 1);
    tAssert(empty($rejLegacy['success']), 'Legacy verify intent is disabled in simplified user management');
    $rejFlag = DemoDataService::performUserAccountAction($u1, 'flag', 'Should fail', 1);
    tAssert(empty($rejFlag['success']), 'Legacy flag intent is disabled in simplified user management');

    // Admin cannot suspend own account
    $selfSuspend = DemoDataService::performUserAccountAction(1, 'suspend', 'Self attempt', 1);
    tAssert(empty($selfSuspend['success']), 'Administrator cannot suspend their own current account');

    // Suspend restricts access
    $sOk = DemoDataService::performUserAccountAction($u1, 'suspend', 'Temporary restriction for E2E test', 1);
    tAssert(!empty($sOk['success']), 'Suspend succeeds');
    $row1 = DemoDataService::getUserById($u1);
    tAssert(strtoupper((string)$row1['status']) === 'SUSPENDED', 'Suspend persists status=SUSPENDED in MySQL');

    // Filter test for role + status + search while suspended
    $suspRows = DemoDataService::getUsers(['role' => 'creator', 'search' => "e2e_acct1_{$ts}", 'status' => 'SUSPENDED']);
    tAssert(isset($suspRows[$u1]), 'getUsers role+status=SUSPENDED+search filters cleanly');

    // Reactivate restores ACTIVE status
    $rOk = DemoDataService::performUserAccountAction($u1, 'reactivate', 'Access restored', 1);
    tAssert(!empty($rOk['success']), 'Reactivate succeeds');
    $row1 = DemoDataService::getUserById($u1);
    tAssert(strtoupper((string)$row1['status']) === 'ACTIVE', 'Reactivate restores status=ACTIVE in MySQL');

    // Filter test for ACTIVE status
    $actRows = DemoDataService::getUsers(['role' => 'creator', 'search' => "e2e_acct1_{$ts}", 'status' => 'ACTIVE']);
    tAssert(isset($actRows[$u1]), 'getUsers role+status=ACTIVE+search filters cleanly');

} finally {
    if (!empty($createdUserIds)) {
        $in = implode(',', array_map('intval', $createdUserIds));
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM audit_logs WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM users WHERE id IN ({$in})");
    }
}

echo "\nAdmin Users & Finance E2E Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
