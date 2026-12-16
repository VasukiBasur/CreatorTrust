<?php
/**
 * CreatorTrust — Instant Per-User Theme Preference Endpoint (Light / Dark)
 * Persists user preference directly to MySQL users.theme_preference and syncs session.
 */

require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';

header('Content-Type: application/json; charset=utf-8');

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Authentication required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST required.']);
    exit;
}

$user = Auth::requireAuth();
if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF security token.']);
    exit;
}

$theme = strtolower(trim((string)($_POST['theme'] ?? 'light')));
if (!in_array($theme, ['light', 'dark'], true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Theme must be light or dark.']);
    exit;
}

$ok = DemoDataService::updateUserTheme((int)$user['id'], $theme);
// Sync shared browser cookie so Light/Dark selection persists immediately across navigation & portals
if (!headers_sent()) {
    setcookie('ct_theme', $theme, [
        'expires' => time() + (365 * 24 * 60 * 60),
        'path' => '/',
        'httponly' => false,
        'samesite' => 'Lax',
    ]);
}
$_COOKIE['ct_theme'] = $theme;
echo json_encode([
    'success' => $ok,
    'theme' => $theme,
    'message' => $ok ? ('Switched to ' . ucfirst($theme) . ' Mode.') : 'Failed to save theme preference.',
]);
