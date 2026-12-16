<?php
/**
 * CreatorTrust — Shared PRG POST Handler for Bank Account Management (Creator & Brand)
 * Include BEFORE includes/header.php on bank_accounts.php, profile.php, and brand.php.
 */

$bankPostAction = trim((string)($_POST['bank_action'] ?? ''));
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array($bankPostAction, ['add_bank_account', 'edit_bank_account', 'set_primary_bank', 'delete_bank_account'], true)) {
    require_once __DIR__ . '/auth_helper.php';
    require_once __DIR__ . '/format_helper.php';
    require_once __DIR__ . '/../services/DemoDataService.php';
    require_once __DIR__ . '/../services/WalletBankService.php';

    $bkUser = Auth::requireAuth();
    $bkRole = strtolower((string)($bkUser['role'] ?? ''));
    $bkUid = (int)($bkUser['id'] ?? 0);
    $bkDefaultRedirect = ($bkRole === 'brand') ? '/brand.php?tab=profile#ct-bank-accounts-section' : '/profile.php#ct-bank-accounts-section';
    $bkRedirect = trim((string)($_POST['bank_redirect'] ?? ($bankRedirectDefault ?? $bkDefaultRedirect)));
    if ($bkRedirect === '' || str_starts_with($bkRedirect, 'http') || !str_starts_with($bkRedirect, '/')) {
        $bkRedirect = $bkDefaultRedirect;
    }

    if (!in_array($bkRole, ['creator', 'brand'], true)) {
        http_response_code(403);
        exit('Unauthorized: Only Creator and Brand accounts can manage linked bank accounts.');
    }

    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['ct_bank_flash'] = [
            'type' => 'error',
            'text' => 'Session security token expired. Please refresh and try again.',
        ];
        header('Location: ' . BASE_URL . $bkRedirect);
        exit;
    }

    $res = ['success' => false, 'error' => 'Unsupported bank action.'];
    if ($bankPostAction === 'add_bank_account') {
        $res = WalletBankService::addUserBankAccount($bkUid, $_POST);
    } elseif ($bankPostAction === 'edit_bank_account') {
        $aid = (int)($_POST['bank_account_id'] ?? 0);
        $res = WalletBankService::updateUserBankAccount($bkUid, $aid, $_POST);
    } elseif ($bankPostAction === 'set_primary_bank') {
        $aid = (int)($_POST['bank_account_id'] ?? 0);
        $res = WalletBankService::setPrimaryBankAccount($bkUid, $aid);
    } elseif ($bankPostAction === 'delete_bank_account') {
        $aid = (int)($_POST['bank_account_id'] ?? 0);
        $res = WalletBankService::deleteUserBankAccount($bkUid, $aid);
    }

    $_SESSION['ct_bank_flash'] = !empty($res['success'])
        ? ['type' => 'success', 'text' => (string)($res['message'] ?? 'Bank account updated.')]
        : ['type' => 'error', 'text' => (string)($res['error'] ?? 'Unable to update bank account.')];

    header('Location: ' . BASE_URL . $bkRedirect);
    exit;
}
