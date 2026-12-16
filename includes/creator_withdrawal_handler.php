<?php
/**
 * CreatorTrust — Shared PRG POST Handler for Creator Earnings Withdrawal
 * Include BEFORE includes/header.php on dashboard.php and escrow.php.
 */

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (($_POST['creator_action'] ?? '') === 'withdraw_earnings')) {
    require_once __DIR__ . '/auth_helper.php';
    require_once __DIR__ . '/format_helper.php';
    require_once __DIR__ . '/../services/DemoDataService.php';

    $wdUser = Auth::requireAuth();
    $wdRole = strtolower((string)($wdUser['role'] ?? ''));
    $wdRedirect = $wdRedirectPath ?? '/escrow.php#crt-withdrawal-section';

    if ($wdRole !== 'creator') {
        http_response_code(403);
        $_SESSION['crt_wd_flash'] = [
            'type' => 'error',
            'text' => 'Unauthorized: Only Creator accounts can withdraw creator earnings.',
        ];
        exit('Unauthorized: Only Creator accounts can withdraw creator earnings.');
    }

    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['crt_wd_flash'] = [
            'type' => 'error',
            'text' => 'Security token expired. Please refresh and try again.',
        ];
        header('Location: ' . BASE_URL . $wdRedirect);
        exit;
    }

    $reqAmount = (float)($_POST['withdraw_amount'] ?? 0);
    $idemKey = trim((string)($_POST['withdrawal_idempotency_key'] ?? ''));
    $payoutMethod = trim((string)($_POST['payout_method'] ?? 'SIMULATED_WALLET'));
    $bankAccountId = (int)($_POST['bank_account_id'] ?? 0);

    $res = DemoDataService::processCreatorWithdrawal((int)$wdUser['id'], $reqAmount, $idemKey, $payoutMethod, $bankAccountId);
    if (!empty($res['success'])) {
        $_SESSION['crt_wd_nonce'] = 'wdn_' . (int)$wdUser['id'] . '_' . bin2hex(random_bytes(8));
        $_SESSION['crt_wd_flash'] = [
            'type' => 'success',
            'text' => $res['message'] ?? 'Withdrawal completed successfully.',
        ];
    } else {
        $_SESSION['crt_wd_flash'] = [
            'type' => 'error',
            'text' => $res['error'] ?? 'Unable to complete withdrawal.',
        ];
    }

    header('Location: ' . BASE_URL . $wdRedirect);
    exit;
}
