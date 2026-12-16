<?php
/**
 * CreatorTrust — Logout Handler
 * Securely terminates session, cleans cookies, and redirects with message.
 */

require_once __DIR__ . '/../includes/auth_helper.php';

$currentUser = Auth::user();
if ($currentUser && !empty($currentUser['id'])) {
    $logoutAction = (strtolower($currentUser['role'] ?? '') === 'admin') ? 'ADMIN_LOGOUT' : 'USER_LOGOUT';
    DemoDataService::addAuditLog('user', (int)$currentUser['id'], $logoutAction, "Signed out cleanly (" . ($currentUser['role'] ?? 'user') . ")", (int)$currentUser['id']);
}

Auth::logout();

header("Location: " . BASE_URL . "/auth/login.php?logged_out=1");
exit;
