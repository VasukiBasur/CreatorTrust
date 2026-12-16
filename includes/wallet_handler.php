<?php
/**
 * CreatorTrust — PRG POST Handler for Unified Wallet Operations (Creator & Brand)
 * Include BEFORE includes/header.php on wallet.php.
 */

$wtPostAction = trim((string)($_POST['wallet_action'] ?? ''));
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array($wtPostAction, ['brand_add_money', 'brand_withdraw_bank', 'creator_withdraw_bank'], true)) {
    require_once __DIR__ . '/auth_helper.php';
    require_once __DIR__ . '/format_helper.php';
    require_once __DIR__ . '/../services/DemoDataService.php';
    require_once __DIR__ . '/../services/WalletBankService.php';

    $wUser = Auth::requireAuth();
    $wRole = strtolower((string)($wUser['role'] ?? ''));
    $wUid = (int)($wUser['id'] ?? 0);

    if (!in_array($wRole, ['creator', 'brand'], true)) {
        http_response_code(403);
        exit('Unauthorized: Only Creator and Brand accounts can access Wallet actions.');
    }

    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['ct_wallet_flash'] = [
            'type' => 'error',
            'text' => 'Session security token expired. Please refresh and try again.',
        ];
        header('Location: ' . BASE_URL . '/wallet.php');
        exit;
    }

    $amount = (float)($_POST['amount'] ?? 0);
    $idemKey = trim((string)($_POST['wallet_idempotency_key'] ?? ''));
    $res = ['success' => false, 'error' => 'Invalid wallet action.'];

    if ($wtPostAction === 'brand_add_money') {
        if ($wRole !== 'brand') {
            http_response_code(403);
            $_SESSION['ct_wallet_flash'] = ['type' => 'error', 'text' => 'Unauthorized: Only Brand accounts can add funds.'];
            exit('Unauthorized: Only Brand accounts can add funds.');
        }
        $payMethod = trim((string)($_POST['payment_method'] ?? 'UPI_SIMULATED'));
        $res = WalletBankService::addBrandFunds($wUid, $amount, $payMethod, $idemKey);
    } elseif ($wtPostAction === 'brand_withdraw_bank') {
        if ($wRole !== 'brand') {
            http_response_code(403);
            $_SESSION['ct_wallet_flash'] = ['type' => 'error', 'text' => 'Unauthorized: Only Brand accounts can execute brand withdrawals.'];
            exit('Unauthorized: Only Brand accounts can execute brand withdrawals.');
        }
        $bankId = (int)($_POST['bank_account_id'] ?? 0);
        $res = WalletBankService::withdrawBrandFunds($wUid, $amount, $bankId, $idemKey);
    } elseif ($wtPostAction === 'creator_withdraw_bank') {
        if ($wRole !== 'creator') {
            http_response_code(403);
            $_SESSION['ct_wallet_flash'] = ['type' => 'error', 'text' => 'Unauthorized: Only Creator accounts can withdraw creator earnings.'];
            exit('Unauthorized: Only Creator accounts can withdraw creator earnings.');
        }
        $bankId = (int)($_POST['bank_account_id'] ?? 0);
        if ($bankId <= 0) {
            $res = ['success' => false, 'error' => 'Please select one of your saved bank accounts before withdrawing.'];
        } else {
            $res = DemoDataService::processCreatorWithdrawal($wUid, $amount, $idemKey, 'BANK_TRANSFER_SIMULATED', $bankId);
        }
    }

    if (!empty($res['success'])) {
        $_SESSION['ct_wallet_nonce'] = 'wtn_' . $wUid . '_' . bin2hex(random_bytes(8));
        $_SESSION['ct_wallet_flash'] = [
            'type' => 'success',
            'text' => (string)($res['message'] ?? 'Wallet transaction completed successfully.'),
        ];
    } else {
        $_SESSION['ct_wallet_flash'] = [
            'type' => 'error',
            'text' => (string)($res['error'] ?? 'Unable to complete wallet transaction.'),
        ];
    }

    header('Location: ' . BASE_URL . '/wallet.php');
    exit;
}
