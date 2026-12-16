<?php
declare(strict_types=1);

/**
 * CreatorTrust — Comprehensive Bank Account & Wallet Management E2E + Security Suite
 * Tests Creator, Brand, and Security cases on isolated temporary accounts without mutating demo records.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/WalletBankService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function bwCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function bwHttp(string $url, string $cookieFile, ?array $postFields = null): array {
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

function bwLogin(string $baseUrl, string $email, string $password, string $cookieFile): void {
    $pg = bwHttp("{$baseUrl}/auth/login.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $pg['body'], $m);
    bwHttp("{$baseUrl}/auth/login.php", $cookieFile, [
        'csrf_token' => $m[1] ?? '',
        'email' => $email,
        'password' => $password,
    ]);
}

function bwHidden(string $html, string $fieldName): string {
    if (preg_match('/name=["\']' . preg_quote($fieldName, '/') . '["\']\s+value=["\']([^"\']*)["\']/', $html, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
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
$creatorAId = 0;
$creatorBId = 0;
$cid1 = 0;
$cid2 = 0;
$cookies = [];

try {
    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'brand', 'ACTIVE', ?, 'youtube', 5000.00)",
        ['BW Brand ' . $uniq, "bw_brand_{$uniq}@test.local", $pwHash, "@bw_br_{$uniq}"]
    );
    $brandId = (int)Database::lastInsertId();

    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'creator', 'ACTIVE', ?, 'youtube', 0.00)",
        ['BW Creator A ' . $uniq, "bw_creator_a_{$uniq}@test.local", $pwHash, "@bw_cra_{$uniq}"]
    );
    $creatorAId = (int)Database::lastInsertId();

    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'creator', 'ACTIVE', ?, 'instagram', 1000.00)",
        ['BW Creator B ' . $uniq, "bw_creator_b_{$uniq}@test.local", $pwHash, "@bw_crb_{$uniq}"]
    );
    $creatorBId = (int)Database::lastInsertId();

    $cA = tempnam(sys_get_temp_dir(), 'bw_ca_');
    $cB = tempnam(sys_get_temp_dir(), 'bw_cb_');
    $bC = tempnam(sys_get_temp_dir(), 'bw_br_');
    $cookies = [$cA, $cB, $bC];

    bwLogin($baseUrl, "bw_creator_a_{$uniq}@test.local", 'password123', $cA);
    bwLogin($baseUrl, "bw_creator_b_{$uniq}@test.local", 'password123', $cB);
    bwLogin($baseUrl, "bw_brand_{$uniq}@test.local", 'password123', $bC);

    // -------------------------------------------------------------------------
    // CREATOR PART A: BANK ACCOUNT CRUD + MASKING + PRIMARY + PENDING GUARD
    // -------------------------------------------------------------------------
    $profPgA = bwHttp("{$baseUrl}/profile.php", $cA);
    $csrfProfA = bwHidden($profPgA['body'], 'csrf_token');

    // Invalid bank details rejected
    $invIfsc = WalletBankService::addUserBankAccount($creatorAId, [
        'bank_name' => 'HDFC Bank',
        'account_holder_name' => 'Test Creator A',
        'account_number' => '123456784521',
        'confirm_account_number' => '123456784521',
        'ifsc_code' => 'BADIFSC',
        'registered_mobile' => '9876543210',
        'account_type' => 'SAVINGS',
    ]);
    $invMismatch = WalletBankService::addUserBankAccount($creatorAId, [
        'bank_name' => 'HDFC Bank',
        'account_holder_name' => 'Test Creator A',
        'account_number' => '123456784521',
        'confirm_account_number' => '123456789999',
        'ifsc_code' => 'HDFC0001234',
        'registered_mobile' => '9876543210',
        'account_type' => 'SAVINGS',
    ]);
    $invMobile = WalletBankService::addUserBankAccount($creatorAId, [
        'bank_name' => 'HDFC Bank',
        'account_holder_name' => 'Test Creator A',
        'account_number' => '123456784521',
        'confirm_account_number' => '123456784521',
        'ifsc_code' => 'HDFC0001234',
        'registered_mobile' => '12345',
        'account_type' => 'SAVINGS',
    ]);
    bwCheck(
        '1. Invalid bank details (IFSC, mismatching account numbers, invalid mobile) rejected cleanly',
        empty($invIfsc['success']) && empty($invMismatch['success']) && empty($invMobile['success'])
    );

    // Add Account 1 via HTTP POST on profile.php, Add Account 2 via bank_accounts.php
    $addBk1 = bwHttp("{$baseUrl}/profile.php", $cA, [
        'csrf_token' => $csrfProfA,
        'bank_action' => 'add_bank_account',
        'bank_redirect' => '/profile.php#ct-bank-accounts-section',
        'bank_name' => 'HDFC Bank',
        'account_holder_name' => 'Creator Alpha',
        'account_number' => '501002344521',
        'confirm_account_number' => '501002344521',
        'ifsc_code' => 'HDFC0001234',
        'registered_mobile' => '9876543210',
        'account_type' => 'SAVINGS',
    ]);
    $bkPgA = bwHttp("{$baseUrl}/bank_accounts.php", $cA);
    $csrfBkA = bwHidden($bkPgA['body'], 'csrf_token');
    $addBk2 = bwHttp("{$baseUrl}/bank_accounts.php", $cA, [
        'csrf_token' => $csrfBkA,
        'bank_action' => 'add_bank_account',
        'bank_redirect' => '/bank_accounts.php',
        'bank_name' => 'ICICI Bank',
        'account_holder_name' => 'Creator Alpha Current',
        'account_number' => '000405678910',
        'confirm_account_number' => '000405678910',
        'ifsc_code' => 'ICIC0000456',
        'registered_mobile' => '9876543211',
        'account_type' => 'CURRENT',
    ]);

    $crBanks = WalletBankService::getUserBankAccounts($creatorAId);
    $bk1 = null;
    $bk2 = null;
    foreach ($crBanks as $b) {
        if ($b['bank_name'] === 'HDFC Bank') $bk1 = $b;
        if ($b['bank_name'] === 'ICICI Bank') $bk2 = $b;
    }

    // Verify full account numbers NEVER appear in service output or rendered HTML
    $htmlAfterAdd = bwHttp("{$baseUrl}/bank_accounts.php", $cA)['body'] . bwHttp("{$baseUrl}/profile.php", $cA)['body'];
    bwCheck(
        '2. Creator adds multiple bank accounts; full account numbers masked (XXXX XXXX 4521) & never exposed in UI/service',
        count($crBanks) === 2
        && $bk1 !== null && $bk2 !== null
        && $bk1['account_masked'] === 'XXXX XXXX 4521'
        && $bk2['account_masked'] === 'XXXX XXXX 8910'
        && !empty($bk1['is_primary'])
        && empty($bk2['is_primary'])
        && !str_contains($htmlAfterAdd, '501002344521')
        && !str_contains($htmlAfterAdd, '000405678910')
        && str_contains($htmlAfterAdd, 'XXXX XXXX 4521')
    );

    // Edit Account 2 & Set Primary to Account 2 via HTTP POST
    $editBk2 = bwHttp("{$baseUrl}/bank_accounts.php", $cA, [
        'csrf_token' => bwHidden($htmlAfterAdd, 'csrf_token'),
        'bank_action' => 'edit_bank_account',
        'bank_redirect' => '/bank_accounts.php',
        'bank_account_id' => (string)$bk2['id'],
        'bank_name' => 'ICICI Corporate Bank',
        'account_holder_name' => 'Creator Alpha Edited',
        'account_number' => '',
        'confirm_account_number' => '',
        'ifsc_code' => 'ICIC0000999',
        'registered_mobile' => '9876543212',
        'account_type' => 'CURRENT',
    ]);
    $setPrim2 = bwHttp("{$baseUrl}/bank_accounts.php", $cA, [
        'csrf_token' => bwHidden($editBk2['body'], 'csrf_token'),
        'bank_action' => 'set_primary_bank',
        'bank_redirect' => '/bank_accounts.php',
        'bank_account_id' => (string)$bk2['id'],
    ]);
    $crBanksAfterEdit = WalletBankService::getUserBankAccounts($creatorAId);
    $primCheck = false;
    foreach ($crBanksAfterEdit as $b) {
        if ((int)$b['id'] === (int)$bk2['id'] && $b['bank_name'] === 'ICICI Corporate Bank' && $b['ifsc_code'] === 'ICIC0000999' && !empty($b['is_primary'])) {
            $primCheck = true;
        }
    }

    // Pending withdrawal deletion guard on Account 1
    $pendRef = 'PEND-CHK-' . $uniq;
    WalletBankService::recordTransactionInTx([
        'user_id' => $creatorAId,
        'bank_account_id' => (int)$bk1['id'],
        'reference_code' => $pendRef,
        'idempotency_key' => 'pend_guard_' . $uniq,
        'transaction_type' => 'BANK_WITHDRAWAL',
        'direction' => 'DEBIT',
        'amount' => 100.00,
        'payment_method' => 'BANK_TRANSFER_SIMULATED',
        'bank_masked' => 'HDFC Bank • XXXX XXXX 4521',
        'status' => 'PENDING',
        'notes' => 'Pending withdrawal deletion guard test',
    ]);
    $delBlockedPending = WalletBankService::deleteUserBankAccount($creatorAId, (int)$bk1['id']);
    Database::execute("DELETE FROM wallet_transactions WHERE reference_code = ?", [$pendRef]);
    $delAllowedAfter = bwHttp("{$baseUrl}/bank_accounts.php", $cA, [
        'csrf_token' => bwHidden($setPrim2['body'], 'csrf_token'),
        'bank_action' => 'delete_bank_account',
        'bank_redirect' => '/bank_accounts.php',
        'bank_account_id' => (string)$bk1['id'],
    ]);
    $crBanksAfterDel = WalletBankService::getUserBankAccounts($creatorAId);
    bwCheck(
        '3. Edit bank account, switch Primary Bank Account, block delete on pending withdrawal, and delete cleanly after',
        $primCheck
        && empty($delBlockedPending['success'])
        && count($crBanksAfterDel) === 1
        && (int)$crBanksAfterDel[0]['id'] === (int)$bk2['id']
        && str_contains($delAllowedAfter['body'], 'removed')
    );

    // -------------------------------------------------------------------------
    // BRAND PART: ADD MONEY, IDEMPOTENCY, FUND ESCROW, REFUND, WITHDRAW UNUSED
    // -------------------------------------------------------------------------
    $wBrandPg1 = bwHttp("{$baseUrl}/wallet.php", $bC);
    $bCsrf1 = bwHidden($wBrandPg1['body'], 'csrf_token');
    $bIdem1 = bwHidden($wBrandPg1['body'], 'wallet_idempotency_key');

    // Brand Add Money ₹25,000 via HTTP POST
    $addMoneyRes = bwHttp("{$baseUrl}/wallet.php", $bC, [
        'csrf_token' => $bCsrf1,
        'wallet_action' => 'brand_add_money',
        'wallet_idempotency_key' => $bIdem1,
        'amount' => '25000.00',
        'payment_method' => 'UPI_SIMULATED',
    ]);
    // Duplicate top-up blocked
    $dupAddRes = WalletBankService::addBrandFunds($brandId, 25000.00, 'UPI_SIMULATED', $bIdem1);
    $brandBalAfterAdd = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'];
    bwCheck(
        '4. Brand Add Money (+₹25,000 -> ₹30,000) succeeds via HTTP POST; duplicate top-up blocked',
        str_contains($addMoneyRes['body'], 'added to your simulated wallet')
        && abs($brandBalAfterAdd - 30000.00) < 0.01
        && empty($dupAddRes['success'])
    );

    // Brand creates Campaign 1 (₹10,000: 40% First Payment, 60% Second Payment) & funds escrow
    $c1Res = DemoDataService::createCampaign([
        'title' => 'BW Campaign 1 ' . $uniq,
        'product_name' => 'Studio Headset',
        'description' => 'Wallet escrow + two-stage withdrawal E2E verification.',
        'budget' => 10000.00,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'youtube',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Dedicated Review',
        'retention_hours' => 24,
        'deadline' => date('Y-m-d', strtotime('+14 days')),
        'milestone_1_pct' => 0,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 60,
    ], $brandId);
    $cid1 = (int)($c1Res['id'] ?? 0);
    Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cid1]);
    Database::execute(
        "INSERT INTO campaign_milestones (campaign_id, milestone_order, title, condition_code, condition_label, percentage, amount, status)
         VALUES (?, 1, 'First Payment', 'CONTENT_APPROVED', 'After approval', 40.00, 4000.00, 'PENDING'),
                (?, 2, 'Second Payment', 'RETENTION_COMPLETED', 'After retention', 60.00, 6000.00, 'PENDING')",
        [$cid1, $cid1]
    );
    $inv1 = DemoDataService::inviteCreatorToCampaign($cid1, $creatorAId, $brandId, 'BW invite 1');
    DemoDataService::acceptOffer((int)$inv1['offer_id'], $creatorAId);
    $fund1 = DemoDataService::fundBrandEscrow($cid1, $brandId);

    // Brand creates Campaign 2 (₹8,000), funds escrow, and receives refund on cancel
    $c2Res = DemoDataService::createCampaign([
        'title' => 'BW Refund Camp ' . $uniq,
        'product_name' => 'Webcam Pro',
        'description' => 'Refund wallet test',
        'budget' => 8000.00,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'youtube',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Short Video',
        'retention_hours' => 24,
        'deadline' => date('Y-m-d', strtotime('+10 days')),
        'milestone_1_pct' => 0,
        'milestone_2_pct' => 50,
        'milestone_3_pct' => 50,
    ], $brandId);
    $cid2 = (int)($c2Res['id'] ?? 0);
    $fund2 = DemoDataService::fundBrandEscrow($cid2, $brandId);
    $ref2 = DemoDataService::refundEscrow($cid2, $brandId, 'Brand cancelled before production');

    $brandWallet1 = WalletBankService::getWalletDashboardData($brandId, 'brand');
    // Balance: 30000 - 10000 (camp1 held) - 8000 (camp2 held) + 8000 (camp2 refund) = 20000, held = 10000
    bwCheck(
        '5. Brand escrow funding (₹10,000 held) & refund (+₹8,000) reflect accurately in Brand wallet balance & Escrow Held KPI',
        !empty($fund1['success'])
        && !empty($fund2['success'])
        && $ref2 === true
        && abs((float)$brandWallet1['available_balance'] - 20000.00) < 0.01
        && abs((float)$brandWallet1['total_escrow_held'] - 10000.00) < 0.01
        && abs((float)$brandWallet1['total_money_added'] - 25000.00) < 0.01
    );

    // Brand adds a bank account & tries withdrawing ₹25,000 (exceeding available ₹20,000 / attempting held escrow) -> blocked; withdraws ₹5,000 -> succeeds!
    $brandBankRes = WalletBankService::addUserBankAccount($brandId, [
        'bank_name' => 'Axis Bank',
        'account_holder_name' => 'BW Brand Pvt Ltd',
        'account_number' => '912020045678',
        'confirm_account_number' => '912020045678',
        'ifsc_code' => 'UTIB0000123',
        'registered_mobile' => '9811122233',
        'account_type' => 'CURRENT',
    ]);
    $brandBankId = (int)($brandBankRes['account_id'] ?? 0);
    $brandHeldWithdrawBlocked = WalletBankService::withdrawBrandFunds($brandId, 25000.00, $brandBankId, 'bwd_held_' . $uniq);

    $wBrandPg2 = bwHttp("{$baseUrl}/wallet.php", $bC);
    $bWdPost = bwHttp("{$baseUrl}/wallet.php", $bC, [
        'csrf_token' => bwHidden($wBrandPg2['body'], 'csrf_token'),
        'wallet_action' => 'brand_withdraw_bank',
        'wallet_idempotency_key' => bwHidden($wBrandPg2['body'], 'wallet_idempotency_key'),
        'amount' => '5000.00',
        'bank_account_id' => (string)$brandBankId,
    ]);
    $dupBrandWd = WalletBankService::withdrawBrandFunds($brandId, 5000.00, $brandBankId, bwHidden($wBrandPg2['body'], 'wallet_idempotency_key'));
    $brandWallet2 = WalletBankService::getWalletDashboardData($brandId, 'brand');
    $bTypes = array_unique(array_map(fn($t) => $t['type_label'], $brandWallet2['transactions']));
    bwCheck(
        '6. Brand cannot withdraw held escrow (₹25k blocked); unused balance withdrawal (₹5k) & duplicate guard succeed with complete ledger',
        !empty($brandBankRes['success'])
        && empty($brandHeldWithdrawBlocked['success'])
        && str_contains($bWdPost['body'], 'withdrawn')
        && empty($dupBrandWd['success'])
        && abs((float)$brandWallet2['available_balance'] - 15000.00) < 0.01
        && abs((float)$brandWallet2['total_withdrawn'] - 5000.00) < 0.01
        && in_array('Money Added', $bTypes, true)
        && in_array('Escrow Hold', $bTypes, true)
        && in_array('Refund', $bTypes, true)
        && in_array('Bank Withdrawal', $bTypes, true)
    );

    // -------------------------------------------------------------------------
    // CREATOR PART B: FIRST + SECOND ESCROW PAYMENTS -> WITHDRAW TO SAVED BANK
    // -------------------------------------------------------------------------
    // Unreleased escrow withdrawal still blocked for Creator
    $crHeldBlocked = DemoDataService::processCreatorWithdrawal($creatorAId, 500.00, 'cr_held_' . $uniq, 'BANK_TRANSFER_SIMULATED', (int)$bk2['id']);

    // Creator submits & Brand approves -> release First Payment
    DemoDataService::submitCreatorDeliverable($creatorAId, $cid1, 'https://www.youtube.com/watch?v=jNQXAC9IVRw', 'youtube', 'Sponsored integration');
    $did = (int)(Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$cid1])['id'] ?? 0);
    DemoDataService::reviewBrandDeliverable($did, $brandId, 'APPROVED', 'Approved');
    $ms1 = Database::fetch("SELECT id FROM campaign_milestones WHERE campaign_id = ? AND condition_code = 'CONTENT_APPROVED' LIMIT 1", [$cid1]);
    $rel1 = DemoDataService::releaseMilestoneEscrow((int)$ms1['id'], $brandId);
    $firstNet = (float)($rel1['net_payout'] ?? 0);

    $wCrPg1 = bwHttp("{$baseUrl}/wallet.php", $cA);
    $crWd1Post = bwHttp("{$baseUrl}/wallet.php", $cA, [
        'csrf_token' => bwHidden($wCrPg1['body'], 'csrf_token'),
        'wallet_action' => 'creator_withdraw_bank',
        'wallet_idempotency_key' => bwHidden($wCrPg1['body'], 'wallet_idempotency_key'),
        'amount' => number_format($firstNet, 2, '.', ''),
        'bank_account_id' => (string)$bk2['id'],
    ]);
    // Duplicate creator withdrawal blocked
    $dupCrWd1 = DemoDataService::processCreatorWithdrawal($creatorAId, $firstNet, bwHidden($wCrPg1['body'], 'wallet_idempotency_key'), 'BANK_TRANSFER_SIMULATED', (int)$bk2['id']);

    // Complete retention -> release Second Payment -> withdraw via wallet.php
    Database::execute("UPDATE deliverables SET status = 'VERIFIED', link_status = 'VERIFIED', retention_status = 'RETAINED', current_check_count = 3 WHERE id = ?", [$did]);
    Database::execute("UPDATE verification_logs SET status = 'VERIFIED', http_status_code = 200, executed_at = COALESCE(executed_at, NOW()) WHERE deliverable_id = ?", [$did]);
    DemoDataService::syncCampaignMilestoneStatuses($cid1);
    $ms2 = Database::fetch("SELECT id FROM campaign_milestones WHERE campaign_id = ? AND condition_code = 'RETENTION_COMPLETED' LIMIT 1", [$cid1]);
    $rel2 = DemoDataService::releaseMilestoneEscrow((int)$ms2['id'], $brandId);
    $secondNet = (float)($rel2['net_payout'] ?? 0);

    $wCrPg2 = bwHttp("{$baseUrl}/wallet.php", $cA);
    $crWd2Post = bwHttp("{$baseUrl}/wallet.php", $cA, [
        'csrf_token' => bwHidden($wCrPg2['body'], 'csrf_token'),
        'wallet_action' => 'creator_withdraw_bank',
        'wallet_idempotency_key' => bwHidden($wCrPg2['body'], 'wallet_idempotency_key'),
        'amount' => number_format($secondNet, 2, '.', ''),
        'bank_account_id' => (string)$bk2['id'],
    ]);

    $crWalletFinal = WalletBankService::getWalletDashboardData($creatorAId, 'creator');
    $crTypes = array_unique(array_map(fn($t) => $t['type_label'], $crWalletFinal['transactions']));
    $crBanksMaskedFound = array_filter(array_map(fn($t) => $t['bank_masked'], $crWalletFinal['transactions']), fn($m) => str_contains($m, 'XXXX XXXX 8910'));
    bwCheck(
        '7. Creator unreleased escrow blocked; First & Second Payments withdrawn to saved bank; wallet & transaction history accurate',
        empty($crHeldBlocked['success'])
        && !empty($rel1['success']) && $firstNet > 0
        && str_contains($crWd1Post['body'], 'withdrawn successfully')
        && empty($dupCrWd1['success'])
        && !empty($rel2['success']) && $secondNet > 0
        && str_contains($crWd2Post['body'], 'withdrawn successfully')
        && abs((float)$crWalletFinal['available_balance']) < 0.01
        && abs((float)$crWalletFinal['total_earned'] - ($firstNet + $secondNet)) < 0.01
        && abs((float)$crWalletFinal['total_withdrawn'] - ($firstNet + $secondNet)) < 0.01
        && count($crBanksMaskedFound) >= 2
        && in_array('Creator Payment', $crTypes, true)
        && in_array('Bank Withdrawal', $crTypes, true)
    );

    // -------------------------------------------------------------------------
    // SECURITY: CROSS-USER ACCESS, ROLE ISOLATION, UNAUTHORIZED REQUESTS
    // -------------------------------------------------------------------------
    $crossEdit = WalletBankService::updateUserBankAccount($creatorBId, (int)$bk2['id'], [
        'bank_name' => 'Hacked Bank',
        'account_holder_name' => 'Creator B',
        'ifsc_code' => 'HDFC0001234',
        'registered_mobile' => '9999988888',
        'account_type' => 'SAVINGS',
    ]);
    $crossPrimary = WalletBankService::setPrimaryBankAccount($creatorBId, (int)$bk2['id']);
    $crossDelete = WalletBankService::deleteUserBankAccount($creatorBId, (int)$bk2['id']);
    $crossWithdraw = DemoDataService::processCreatorWithdrawal($creatorBId, 100.00, 'cross_wd_' . $uniq, 'BANK_TRANSFER_SIMULATED', (int)$bk2['id']);
    $crossBrandWithdraw = WalletBankService::withdrawBrandFunds($brandId, 100.00, (int)$bk2['id'], 'cross_br_' . $uniq);

    // Creator trying Brand Add Money HTTP POST -> 403; Brand trying Creator Withdraw HTTP POST -> 403
    $crAddMoneyHttp = bwHttp("{$baseUrl}/wallet.php", $cA, [
        'csrf_token' => bwHidden($wCrPg2['body'], 'csrf_token'),
        'wallet_action' => 'brand_add_money',
        'amount' => '5000.00',
    ]);
    $brCrWdHttp = bwHttp("{$baseUrl}/wallet.php", $bC, [
        'csrf_token' => bwHidden($wBrandPg2['body'], 'csrf_token'),
        'wallet_action' => 'creator_withdraw_bank',
        'amount' => '100.00',
        'bank_account_id' => (string)$brandBankId,
    ]);
    // Negative & excess withdrawal blocked
    $negAdd = WalletBankService::addBrandFunds($brandId, -500.00, 'UPI_SIMULATED', 'neg_' . $uniq);
    $negWd = WalletBankService::withdrawBrandFunds($brandId, -100.00, $brandBankId, 'negwd_' . $uniq);
    $excessBrWd = WalletBankService::withdrawBrandFunds($brandId, 999999.00, $brandBankId, 'exwd_' . $uniq);

    bwCheck(
        '8. Security: cross-user bank edit/primary/delete/withdraw, cross-role wallet HTTP POST, negative & excess amounts all blocked',
        empty($crossEdit['success'])
        && empty($crossPrimary['success'])
        && empty($crossDelete['success'])
        && empty($crossWithdraw['success'])
        && empty($crossBrandWithdraw['success'])
        && $crAddMoneyHttp['code'] === 403
        && $brCrWdHttp['code'] === 403
        && empty($negAdd['success'])
        && empty($negWd['success'])
        && empty($excessBrWd['success'])
    );
} catch (Throwable $e) {
    $fail++;
    echo "[ERROR] Uncaught exception: " . $e->getMessage() . "\n";
} finally {
    foreach ($cookies as $cf) {
        if ($cf && is_file($cf)) @unlink($cf);
    }
    foreach ([$cid1, $cid2] as $cid) {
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
    }
    foreach ([$brandId, $creatorAId, $creatorBId] as $uid) {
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

echo "\nBANK & WALLET E2E SUMMARY: {$pass} passed / {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
