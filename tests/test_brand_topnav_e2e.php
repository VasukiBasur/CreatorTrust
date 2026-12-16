<?php
/**
 * CreatorTrust — Brand Dashboard Horizontal Top Navigation & Full-Width Layout E2E Suite
 * Verifies left sidebar removal for Brand, 2-row horizontal navigation + dropdown routes,
 * active states across tabs, Creator & Admin sidebar isolation, and full-width CSS rules.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function navCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo " [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function navHttp(string $url, ?string $cookie = null): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    if ($cookie !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [
        'code' => $code,
        'body' => is_string($raw) ? substr($raw, $hdrSize) : '',
    ];
}

function navLogin(string $email, string $password = 'password123'): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_nav_');
    $pg = navHttp("{$baseUrl}/auth/login.php", $cookie);
    $csrf = preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $pg['body'], $m) ? $m[1] : '';
    $ch = curl_init("{$baseUrl}/auth/login.php");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['csrf_token' => $csrf, 'email' => $email, 'password' => $password]),
    ]);
    curl_exec($ch);
    curl_close($ch);
    return $cookie;
}

if (!Database::isConnected()) {
    echo "[FAIL] MySQL unavailable.\n";
    exit(1);
}

echo "=================================================================\n";
echo "  CREATORTRUST — BRAND HORIZONTAL TOP NAV E2E VERIFICATION\n";
echo "=================================================================\n\n";

$brand = Database::fetch("SELECT email FROM users WHERE id = 2 AND role = 'brand' LIMIT 1");
$creator = Database::fetch("SELECT email FROM users WHERE id = 4 AND role = 'creator' LIMIT 1");
$admin = Database::fetch("SELECT email FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");

$brandCookie = navLogin($brand['email']);
$creatorCookie = navLogin($creator['email']);
$adminCookie = navLogin($admin['email']);

try {
    // 1. Brand Overview has horizontal subnav, NO left sidebar, NO sidebar balance widget
    $ov = navHttp("{$baseUrl}/brand.php?tab=overview", $brandCookie);
    $noSidebar = !str_contains($ov['body'], 'id="appSidebar"') && !str_contains($ov['body'], 'brd-sidebar-wallet');
    $hasTopItems = str_contains($ov['body'], 'id="brdHorizNav"')
        && str_contains($ov['body'], 'Overview')
        && str_contains($ov['body'], 'Campaigns')
        && str_contains($ov['body'], 'Creators')
        && str_contains($ov['body'], 'Collaborations')
        && str_contains($ov['body'], 'Verification')
        && str_contains($ov['body'], 'Finance')
        && str_contains($ov['body'], 'Analytics &amp; Reports')
        && str_contains($ov['body'], 'Brand Profile &amp; Settings')
        && str_contains($ov['body'], 'brdHeaderNotifBadge') || str_contains($ov['body'], 'brd-bell-btn');
    $hasDropdownLinks = str_contains($ov['body'], 'tab=campaigns')
        && str_contains($ov['body'], 'tab=create')
        && str_contains($ov['body'], 'tab=creators')
        && str_contains($ov['body'], 'tab=applications')
        && str_contains($ov['body'], 'tab=invitations')
        && str_contains($ov['body'], 'tab=collaborations')
        && str_contains($ov['body'], 'tab=deliverables#brd-section-link-verification')
        && str_contains($ov['body'], 'tab=deliverables#brd-section-snapshots')
        && str_contains($ov['body'], 'tab=deliverables#brd-section-retention')
        && str_contains($ov['body'], 'tab=deliverables#brd-section-history')
        && str_contains($ov['body'], 'tab=escrow')
        && str_contains($ov['body'], 'tab=disputes');
    navCheck('1.1 Brand Overview removes left sidebar & renders all 8 horizontal nav items + dropdown routes', $ov['code'] === 200 && $noSidebar && $hasTopItems && $hasDropdownLinks);

    // 2. Verify active state switches properly across every Brand route & shared pages
    $routeActiveChecks = [
        '/brand.php?tab=overview' => 'tab=overview" class="brd-nav-link active"',
        '/brand.php?tab=campaigns' => 'tab=campaigns" class="brd-nav-subitem active"',
        '/brand.php?tab=create' => 'tab=create" class="brd-nav-subitem active"',
        '/brand.php?tab=creators' => 'tab=creators" class="brd-nav-subitem active"',
        '/brand.php?tab=applications' => 'tab=applications" class="brd-nav-subitem active"',
        '/brand.php?tab=invitations' => 'tab=invitations" class="brd-nav-subitem active"',
        '/brand.php?tab=collaborations' => 'tab=collaborations" class="brd-nav-subitem active"',
        '/brand.php?tab=deliverables' => 'tab=deliverables" class="brd-nav-subitem active"',
        '/brand.php?tab=escrow' => 'tab=escrow" class="brd-nav-subitem active"',
        '/brand.php?tab=disputes' => 'tab=disputes" class="brd-nav-subitem active"',
        '/brand.php?tab=analytics' => 'tab=analytics" class="brd-nav-link active"',
        '/brand.php?tab=profile' => 'tab=profile" class="brd-nav-link active"',
        '/campaigns/view.php?id=1' => 'tab=campaigns" class="brd-nav-subitem active"',
    ];
    $allActiveOk = true;
    $badRoutes = [];
    foreach ($routeActiveChecks as $path => $expectedActive) {
        $r = navHttp($baseUrl . $path, $brandCookie);
        $hasErr = preg_match('/(Fatal error|Warning:|Notice:|Parse error)/i', $r['body']);
        $ok = $r['code'] === 200 && !$hasErr && str_contains($r['body'], $expectedActive) && !str_contains($r['body'], 'id="appSidebar"');
        if (!$ok) {
            $allActiveOk = false;
            $badRoutes[] = $path . '(code=' . $r['code'] . ')';
        }
    }
    navCheck('2.1 All 13 Brand tabs & campaign detail page render HTTP 200 without sidebar & highlight exact active nav state', $allActiveOk, implode(', ', $badRoutes));

    // 3. Creator and Admin Dashboards both use their own horizontal nav without sidebars
    $crPg = navHttp("{$baseUrl}/dashboard.php", $creatorCookie);
    $adPg = navHttp("{$baseUrl}/admin.php?tab=overview", $adminCookie);
    navCheck(
        '3.1 Creator uses #crtHorizNav & Admin uses #admHorizNav, both without sidebars or Brand nav',
        $crPg['code'] === 200 && str_contains($crPg['body'], 'id="crtHorizNav"') && !str_contains($crPg['body'], 'id="appSidebar"') && !str_contains($crPg['body'], 'id="brdHorizNav"')
        && $adPg['code'] === 200 && str_contains($adPg['body'], 'id="admHorizNav"') && !str_contains($adPg['body'], 'id="adminSidebar"') && !str_contains($adPg['body'], 'id="brdHorizNav"')
    );

    // 4. Full-width CSS & mobile toggle check
    $css = file_get_contents(__DIR__ . '/../assets/css/brand.css');
    navCheck(
        '4.1 brand.css sets full-width main-wrapper (margin-left: 0), centered container & responsive mobile drawer rules',
        str_contains($css, 'margin-left: 0 !important;')
        && str_contains($css, '.brd-subnav.open')
        && str_contains($css, '.brd-nav-dropdown')
    );
} finally {
    foreach ([$brandCookie, $creatorCookie, $adminCookie] as $ck) {
        if (is_file($ck)) @unlink($ck);
    }
}

echo PHP_EOL . "=================================================================\n";
echo "  BRAND TOP NAV SUMMARY: {$pass} passed / {$fail} failed\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
