<?php
declare(strict_types=1);

/**
 * CreatorTrust — First 10% Payment Lock & Unlock Workflow E2E Test Suite
 * Tests all 11 acceptance criteria using isolated temporary test accounts without modifying demo records.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/WalletBankService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function fpCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function fpHttp(string $url, string $cookieFile, ?array $postFields = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 25,
    ]);
    if ($postFields !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
    }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => (string)$body];
}

function fpLogin(string $baseUrl, string $email, string $password, string $cookieFile): void {
    $pg = fpHttp("{$baseUrl}/auth/login.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $pg['body'], $m);
    fpHttp("{$baseUrl}/auth/login.php", $cookieFile, [
        'csrf_token' => $m[1] ?? '',
        'email' => $email,
        'password' => $password,
    ]);
}

function fpHidden(string $html, string $fieldName): string {
    if (preg_match('/name=["\']' . preg_quote($fieldName, '/') . '["\']\s+value=["\']([^"\']*)["\']/', $html, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }
    return '';
}

function fpElemText(string $html, string $id): string {
    if (preg_match('/id=["\']' . preg_quote($id, '/') . '["\'][^>]*>(.*?)<\/div>/s', $html, $m)) {
        return trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'))));
    }
    return '';
}

if (!Database::isConnected()) {
    fwrite(STDERR, "Database unavailable.\n");
    exit(1);
}

DemoDataService::ensureWorkflowSchemaEnhancements();

$uniq = bin2hex(random_bytes(4));
$pwHash = password_hash('password123', PASSWORD_DEFAULT);
$brandId = 0;
$creatorId = 0;
$cid = 0;
$cookies = [];

try {
    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'brand', 'ACTIVE', ?, 'youtube', 50000.00)",
        ['FP Brand ' . $uniq, "fp_brand_{$uniq}@test.local", $pwHash, "@fp_br_{$uniq}"]
    );
    $brandId = (int)Database::lastInsertId();

    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'creator', 'ACTIVE', ?, 'youtube', 0.00)",
        ['FP Creator ' . $uniq, "fp_creator_{$uniq}@test.local", $pwHash, "@fp_cr_{$uniq}"]
    );
    $creatorId = (int)Database::lastInsertId();

    $bankRes = WalletBankService::addUserBankAccount($creatorId, [
        'bank_name' => 'HDFC Bank',
        'account_holder_name' => 'FP Creator',
        'account_number' => '501009994521',
        'confirm_account_number' => '501009994521',
        'ifsc_code' => 'HDFC0001234',
        'registered_mobile' => '9876543210',
        'account_type' => 'SAVINGS',
    ]);
    $bankId = (int)($bankRes['account_id'] ?? 0);

    $crCookie = tempnam(sys_get_temp_dir(), 'fp_cr_');
    $brCookie = tempnam(sys_get_temp_dir(), 'fp_br_');
    $cookies = [$crCookie, $brCookie];
    fpLogin($baseUrl, "fp_creator_{$uniq}@test.local", 'password123', $crCookie);
    fpLogin($baseUrl, "fp_brand_{$uniq}@test.local", 'password123', $brCookie);

    // Campaign ₹10,000 -> 10% (₹1,000) Stage 1, 40% (₹4,000) Stage 2, 50% (₹5,000) Stage 3
    $cRes = DemoDataService::createCampaign([
        'title' => 'First10 Lock Camp ' . $uniq,
        'product_name' => 'Pro Condenser Mic',
        'description' => 'First 10% lock and unlock on approval test',
        'budget' => 10000.00,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'youtube',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Dedicated Review Video',
        'retention_hours' => 24,
        'retention_days' => 0,
        'deadline' => date('Y-m-d', strtotime('+14 days')),
        'milestone_1_pct' => 10,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 50,
    ], $brandId);
    $cid = (int)($cRes['id'] ?? 0);

    // 1. Invite -> Creator accepts -> Brand holds escrow -> Stage 1 (10% = ₹950 net after 5% default fee) released as LOCKED
    $inv = DemoDataService::inviteCreatorToCampaign($cid, $creatorId, $brandId, 'First 10 lock test');
    DemoDataService::acceptOffer((int)($inv['offer_id'] ?? 0), $creatorId);
    $fund = DemoDataService::fundBrandEscrow($cid, $brandId);

    $wdSum1 = DemoDataService::getCreatorWithdrawalSummary($creatorId);
    $walData1 = WalletBankService::getWalletDashboardData($creatorId, 'creator');
    $walPg1 = fpHttp("{$baseUrl}/wallet.php", $crCookie);
    $dashPg1 = fpHttp("{$baseUrl}/dashboard.php", $crCookie);
    $escPgInit1 = fpHttp("{$baseUrl}/escrow.php", $crCookie);
    $lockedSett = Database::fetch("SELECT * FROM settlements WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cid, $creatorId]);
    $lockedAmt = (float)($lockedSett['settled_amount'] ?? 0);
    $lockedInr = formatINR($lockedAmt);

    fpCheck(
        '1. Brand releases first 10% -> stored as LOCKED pending earnings, NOT withdrawable; wallet.php, dashboard.php, and escrow.php all show Pending / Locked Earnings & disabled Withdraw',
        !empty($fund['success'])
        && ($lockedSett['withdrawal_status'] ?? '') === 'LOCKED'
        && $lockedAmt > 0
        && abs((float)$wdSum1['available_for_withdrawal']) < 0.01
        && abs((float)$wdSum1['pending_locked_earnings'] - $lockedAmt) < 0.01
        && abs((float)$walData1['available_balance']) < 0.01
        && abs((float)$walData1['pending_locked_earnings'] - $lockedAmt) < 0.01
        && str_contains($walPg1['body'], 'Pending / Locked Earnings')
        && str_contains($walPg1['body'], 'Locked – Awaiting Content Approval')
        && str_contains($walPg1['body'], 'Your first payment is secured. It will become available for withdrawal after your submitted content is approved by the Brand.')
        && str_contains($walPg1['body'], 'First Payment – Locked')
        && str_contains($walPg1['body'], 'id="ctOpenWithdrawBankBtn" disabled')
        && fpElemText($dashPg1['body'], 'crtValLockedEarnings') === $lockedInr
        && fpElemText($dashPg1['body'], 'crtValAvailWithdraw') === '₹0.00'
        && str_contains($dashPg1['body'], 'id="crtFirstPayLockedBanner"')
        && (bool)preg_match('/id=["\']crtOpenWithdrawBtn["\'][^>]*\bdisabled\b/s', $dashPg1['body'])
        && fpElemText($escPgInit1['body'], 'crtValLockedEarnings') === $lockedInr
        && fpElemText($escPgInit1['body'], 'crtValAvailWithdraw') === '₹0.00'
        && str_contains($escPgInit1['body'], 'id="crtFirstPayLockedBanner"')
        && (bool)preg_match('/id=["\']crtOpenWithdrawBtn["\'][^>]*\bdisabled\b/s', $escPgInit1['body']),
        "lockedAmt={$lockedAmt}, dashLocked=" . fpElemText($dashPg1['body'], 'crtValLockedEarnings') . ", escLocked=" . fpElemText($escPgInit1['body'], 'crtValLockedEarnings')
    );

    // 2 & 3. Creator cannot withdraw locked earnings via service OR direct HTTP POST (wallet.php or escrow.php)
    $svcLockedWd = DemoDataService::processCreatorWithdrawal($creatorId, $lockedAmt, 'fp_svc_lock_' . $uniq, 'BANK_TRANSFER_SIMULATED', $bankId);
    $httpWalletPost = fpHttp("{$baseUrl}/wallet.php", $crCookie, [
        'csrf_token' => fpHidden($walPg1['body'], 'csrf_token'),
        'wallet_action' => 'creator_withdraw_bank',
        'wallet_idempotency_key' => fpHidden($walPg1['body'], 'wallet_idempotency_key'),
        'amount' => number_format($lockedAmt, 2, '.', ''),
        'bank_account_id' => (string)$bankId,
    ]);
    $escPg1 = fpHttp("{$baseUrl}/escrow.php", $crCookie);
    $httpEscPost = fpHttp("{$baseUrl}/escrow.php", $crCookie, [
        'csrf_token' => fpHidden($escPg1['body'], 'csrf_token'),
        'creator_action' => 'withdraw_earnings',
        'withdrawal_idempotency_key' => fpHidden($escPg1['body'], 'withdrawal_idempotency_key'),
        'withdraw_amount' => number_format($lockedAmt, 2, '.', ''),
        'bank_account_id' => (string)$bankId,
    ]);
    $balAfterBlocked = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    fpCheck(
        '2-3. Service and direct tampered HTTP POST withdrawals of locked earnings strictly blocked; balance stays ₹0',
        empty($svcLockedWd['success'])
        && (str_contains($httpWalletPost['body'], 'Locked') || str_contains($httpWalletPost['body'], 'locked'))
        && (str_contains($httpEscPost['body'], 'Locked') || str_contains($httpEscPost['body'], 'locked'))
        && abs($balAfterBlocked) < 0.01
    );

    // 4. Creator submits content -> first 10% remains LOCKED on dashboard.php and escrow.php
    DemoDataService::submitCreatorDeliverable($creatorId, $cid, 'https://www.youtube.com/watch?v=jNQXAC9IVRw', 'youtube', 'Initial video link');
    $did = (int)(Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$cid])['id'] ?? 0);
    $settAfterSub = Database::fetch("SELECT withdrawal_status FROM settlements WHERE id = ?", [(int)$lockedSett['id']]);
    $escPgSub = fpHttp("{$baseUrl}/escrow.php", $crCookie);
    $dashPgSub = fpHttp("{$baseUrl}/dashboard.php", $crCookie);
    fpCheck(
        '4. Creator submits content URL -> first 10% remains LOCKED in Pending / Locked Earnings on dashboard.php & escrow.php until Brand approval',
        $did > 0
        && ($settAfterSub['withdrawal_status'] ?? '') === 'LOCKED'
        && fpElemText($dashPgSub['body'], 'crtValLockedEarnings') === $lockedInr
        && fpElemText($dashPgSub['body'], 'crtValAvailWithdraw') === '₹0.00'
        && fpElemText($escPgSub['body'], 'crtValLockedEarnings') === $lockedInr
        && fpElemText($escPgSub['body'], 'crtValAvailWithdraw') === '₹0.00'
    );

    // 5. Brand rejects content -> remains LOCKED on dashboard.php and escrow.php
    $rej = DemoDataService::reviewBrandDeliverable($did, $brandId, 'REJECTED', 'Needs disclosure update', 'Missing sponsorship disclosure');
    $settAfterRej = Database::fetch("SELECT withdrawal_status FROM settlements WHERE id = ?", [(int)$lockedSett['id']]);
    $balAfterRej = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    $escPgRej = fpHttp("{$baseUrl}/escrow.php", $crCookie);
    $dashPgRej = fpHttp("{$baseUrl}/dashboard.php", $crCookie);
    fpCheck(
        '5. Brand rejects content -> first 10% stays LOCKED in Pending / Locked Earnings on dashboard.php & escrow.php and balance stays ₹0',
        !empty($rej['success'])
        && ($settAfterRej['withdrawal_status'] ?? '') === 'LOCKED'
        && abs($balAfterRej) < 0.01
        && fpElemText($dashPgRej['body'], 'crtValLockedEarnings') === $lockedInr
        && fpElemText($dashPgRej['body'], 'crtValAvailWithdraw') === '₹0.00'
        && fpElemText($escPgRej['body'], 'crtValLockedEarnings') === $lockedInr
        && fpElemText($escPgRej['body'], 'crtValAvailWithdraw') === '₹0.00'
    );

    // 6. Creator resubmits content -> still LOCKED; failed deliverable check cannot unlock
    $resub = DemoDataService::submitCreatorDeliverable($creatorId, $cid, 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'youtube', 'Updated link with disclosure');
    $settAfterResub = Database::fetch("SELECT withdrawal_status FROM settlements WHERE id = ?", [(int)$lockedSett['id']]);
    $settCountBeforeApprove = (int)(Database::fetch("SELECT COUNT(*) AS c FROM settlements WHERE campaign_id = ?", [$cid])['c'] ?? 0);
    fpCheck(
        '6. Creator resubmits content -> remains LOCKED and creates zero duplicate settlements',
        !empty($resub['success']) && ($settAfterResub['withdrawal_status'] ?? '') === 'LOCKED' && $settCountBeforeApprove === 1
    );

    // 7 & 9. Brand approves content -> unlocks original Stage 1 once, enables Withdraw, sends notification, repeated approval does not duplicate
    $app = DemoDataService::reviewBrandDeliverable($did, $brandId, 'APPROVED', 'Content approved cleanly');
    $dupApp = DemoDataService::reviewBrandDeliverable($did, $brandId, 'APPROVED', 'Repeated approve attempt');
    $settAfterApp = Database::fetch("SELECT withdrawal_status, unlocked_at FROM settlements WHERE id = ?", [(int)$lockedSett['id']]);
    $settCountAfterApprove = (int)(Database::fetch("SELECT COUNT(*) AS c FROM settlements WHERE campaign_id = ?", [$cid])['c'] ?? 0);
    $balAfterApprove = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    $walData2 = WalletBankService::getWalletDashboardData($creatorId, 'creator');
    $walPg2 = fpHttp("{$baseUrl}/wallet.php", $crCookie);
    $dashPg2 = fpHttp("{$baseUrl}/dashboard.php", $crCookie);
    $escPg2 = fpHttp("{$baseUrl}/escrow.php", $crCookie);
    $unlockNotif = Database::fetch(
        "SELECT title, message FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND message LIKE '%Your submitted content has been approved!%' ORDER BY id DESC LIMIT 1",
        [$creatorId, $cid]
    );
    fpCheck(
        '7 & 9. Brand approval unlocks same first 10% once (no duplicate/double-counting across dashboard.php, escrow.php, wallet.php), notifies Creator, & enables Withdraw button',
        !empty($app['success'])
        && empty($dupApp['success'])
        && ($settAfterApp['withdrawal_status'] ?? '') === 'AVAILABLE'
        && !empty($settAfterApp['unlocked_at'])
        && $settCountAfterApprove === 1
        && abs($balAfterApprove - $lockedAmt) < 0.01
        && abs((float)$walData2['pending_locked_earnings']) < 0.01
        && abs((float)$walData2['available_balance'] - $lockedAmt) < 0.01
        && (bool)$unlockNotif
        && str_contains($walPg2['body'], 'First Payment – Available for Withdrawal')
        && str_contains($walPg2['body'], 'id="ctOpenWithdrawBankBtn" onclick="ctOpenWalletWithdrawModal()"')
        && fpElemText($dashPg2['body'], 'crtValLockedEarnings') === '₹0.00'
        && fpElemText($dashPg2['body'], 'crtValAvailWithdraw') === $lockedInr
        && !str_contains($dashPg2['body'], 'id="crtFirstPayLockedBanner"')
        && !preg_match('/id=["\']crtOpenWithdrawBtn["\'][^>]*\bdisabled\b/s', $dashPg2['body'])
        && fpElemText($escPg2['body'], 'crtValLockedEarnings') === '₹0.00'
        && fpElemText($escPg2['body'], 'crtValAvailWithdraw') === $lockedInr
        && !str_contains($escPg2['body'], 'id="crtFirstPayLockedBanner"')
        && !preg_match('/id=["\']crtOpenWithdrawBtn["\'][^>]*\bdisabled\b/s', $escPg2['body'])
    );

    // 8. Creator withdraws unlocked first 10% via HTTP POST to saved bank account
    $wdFirstHttp = fpHttp("{$baseUrl}/wallet.php", $crCookie, [
        'csrf_token' => fpHidden($walPg2['body'], 'csrf_token'),
        'wallet_action' => 'creator_withdraw_bank',
        'wallet_idempotency_key' => fpHidden($walPg2['body'], 'wallet_idempotency_key'),
        'amount' => number_format($lockedAmt, 2, '.', ''),
        'bank_account_id' => (string)$bankId,
    ]);
    $balAfterFirstWd = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    fpCheck(
        '8. Creator successfully withdraws unlocked first 10% to saved bank account (balance returns to ₹0)',
        str_contains($wdFirstHttp['body'], 'withdrawn successfully') && abs($balAfterFirstWd) < 0.01
    );

    // 10. Second (40%) and Third (50%) milestone release + withdrawal workflows remain completely intact
    $ms2 = Database::fetch("SELECT id FROM campaign_milestones WHERE campaign_id = ? AND condition_code = 'CONTENT_APPROVED' LIMIT 1", [$cid]);
    $rel2 = DemoDataService::releaseMilestoneEscrow((int)$ms2['id'], $brandId);
    $ms2Amt = (float)($rel2['net_payout'] ?? 0);

    Database::execute("UPDATE deliverables SET status = 'VERIFIED', link_status = 'VERIFIED', retention_status = 'RETAINED', current_check_count = 3 WHERE id = ?", [$did]);
    Database::execute("UPDATE verification_logs SET status = 'VERIFIED', http_status_code = 200, executed_at = COALESCE(executed_at, NOW()) WHERE deliverable_id = ?", [$did]);
    DemoDataService::syncCampaignMilestoneStatuses($cid);

    $ms3 = Database::fetch("SELECT id FROM campaign_milestones WHERE campaign_id = ? AND condition_code = 'RETENTION_COMPLETED' LIMIT 1", [$cid]);
    $rel3 = DemoDataService::releaseMilestoneEscrow((int)$ms3['id'], $brandId);
    $ms3Amt = (float)($rel3['net_payout'] ?? 0);

    $balAfterS23 = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    $wdS23 = DemoDataService::processCreatorWithdrawal($creatorId, $ms2Amt + $ms3Amt, 'fp_wd_s23_' . $uniq, 'BANK_TRANSFER_SIMULATED', $bankId);
    $balFinal = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    $wdSumFinal = DemoDataService::getCreatorWithdrawalSummary($creatorId);

    fpCheck(
        '10. Second (40%) and Third (50%) payments release immediately as AVAILABLE and withdraw cleanly to saved bank',
        !empty($rel2['success']) && $ms2Amt > 0
        && !empty($rel3['success']) && $ms3Amt > 0
        && abs($balAfterS23 - ($ms2Amt + $ms3Amt)) < 0.01
        && !empty($wdS23['success'])
        && abs($balFinal) < 0.01
        && abs((float)$wdSumFinal['total_amount_earned'] - ($lockedAmt + $ms2Amt + $ms3Amt)) < 0.01
        && abs((float)$wdSumFinal['total_amount_withdrawn'] - ($lockedAmt + $ms2Amt + $ms3Amt)) < 0.01
    );
} catch (Throwable $e) {
    $fail++;
    echo "[ERROR] Uncaught exception: " . $e->getMessage() . "\n";
} finally {
    foreach ($cookies as $cf) {
        if ($cf && is_file($cf)) @unlink($cf);
    }
    if ($cid > 0) {
        Database::execute("DELETE FROM wallet_transactions WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM creator_withdrawals WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM audit_logs WHERE entity_type IN ('campaign','deliverable','verification','escrow','settlement') AND entity_id = ?", [$cid]);
        Database::execute("DELETE FROM notifications WHERE related_campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$cid]);
    }
    foreach ([$brandId, $creatorId] as $uid) {
        if ($uid > 0) {
            Database::execute("DELETE FROM wallet_transactions WHERE user_id = ?", [$uid]);
            Database::execute("DELETE FROM creator_withdrawals WHERE creator_id = ?", [$uid]);
            Database::execute("DELETE FROM user_bank_accounts WHERE user_id = ?", [$uid]);
            Database::execute("DELETE FROM notifications WHERE user_id = ?", [$uid]);
            Database::execute("DELETE FROM audit_logs WHERE user_id = ?", [$uid]);
            Database::execute("DELETE FROM users WHERE id = ?", [$uid]);
        }
    }
}

echo "\nFIRST 10% LOCK & UNLOCK SUMMARY: {$pass} passed / {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
