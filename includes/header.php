<?php
/**
 * CreatorTrust — Common Header Component
 * Enforces session authentication and provides clean HTML head structure.
 */

require_once __DIR__ . '/auth_helper.php';

// Route Protection: Unauthenticated users are redirected to login.php
$currentUser = Auth::requireAuth();
$currentRole = $currentUser['role'] ?? 'brand';
$cookieThemeRaw = strtolower(trim((string)($_COOKIE['ct_theme'] ?? '')));
if ($cookieThemeRaw === 'dark' || $cookieThemeRaw === 'light') {
    $currentTheme = $cookieThemeRaw;
} else {
    $currentTheme = (strtolower((string)($currentUser['theme_preference'] ?? 'light')) === 'dark') ? 'dark' : 'light';
}
$pageTitle = $pageTitle ?? 'Dashboard — CreatorTrust';
$activePage = $activePage ?? 'overview';
$baseUrl = BASE_URL;
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= htmlspecialchars($currentTheme) ?>" data-ct-user-id="<?= (int)($currentUser['id'] ?? 0) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <script>(function(){try{var t=localStorage.getItem('ct_global_theme');if(t!=='dark'&&t!=='light'){var m=document.cookie.match(/(?:^|;\s*)ct_theme=(light|dark)/);if(m)t=m[1];}if(t==='dark'||t==='light'){document.documentElement.setAttribute('data-theme',t);}}catch(e){}})();</script>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23061A38'/%3E%3Cpath d='M16 5l9 3.5V16c0 5.6-3.8 9.9-9 11.4C10.8 25.9 7 21.6 7 16V8.5L16 5z' fill='none' stroke='%23F2B705' stroke-width='2.2'/%3E%3Cpath d='M12 16l2.8 2.8 5.2-5.4' fill='none' stroke='%23FFFFFF' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
    <meta name="description" content="CreatorTrust — Sponsorship Escrow & Content Verification Platform">
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/style.css">
    <?php if ($currentRole === 'creator'):
        $creatorCssV = @filemtime(__DIR__ . '/../assets/css/creator.css') ?: time();
    ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/creator.css?v=<?= $creatorCssV ?>">
    <?php elseif ($currentRole === 'brand'):
        $brandCssV = @filemtime(__DIR__ . '/../assets/css/brand.css') ?: time();
    ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/brand.css?v=<?= $brandCssV ?>">
    <?php endif; ?>
    <?php $themeCssV = @filemtime(__DIR__ . '/../assets/css/theme.css') ?: time(); ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/theme.css?v=<?= $themeCssV ?>">
    <!-- Local Chart.js Bundle (Offline & Online Safe) -->
    <?php $chartJsV = @filemtime(__DIR__ . '/../assets/js/chart.umd.min.js') ?: time(); ?>
    <script src="<?= $baseUrl ?>/assets/js/chart.umd.min.js?v=<?= $chartJsV ?>"></script>
</head>
<body data-theme="<?= htmlspecialchars($currentTheme) ?>"<?= $currentRole === 'creator' ? ' class="creator-shell-body"' : ($currentRole === 'brand' ? ' class="brand-shell-body"' : '') ?>>
<div class="app-container">
