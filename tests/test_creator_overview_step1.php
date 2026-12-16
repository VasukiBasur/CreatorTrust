<?php
/**
 * CreatorTrust — Creator Dashboard Step 1 Verification Suite
 * Validates layout, 12 ordered sidebar items & HTTP 200 targets,
 * Welcome banner & creator photography, 4 real-DB KPI cards,
 * Overview Sections A-D, and isolation of Brand & Admin Dashboards.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function ctest(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo " [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : "") . PHP_EOL;
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : "") . PHP_EOL;
    }
}

function loginCookie(string $email, string $pw = 'password123'): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_crt_');
    $ch = curl_init("{$baseUrl}/auth/login.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookie, CURLOPT_COOKIEFILE => $cookie]);
    $html = curl_exec($ch);
    curl_close($ch);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m);
    $csrf = $m[1] ?? '';

    $ch = curl_init("{$baseUrl}/auth/login.php");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['csrf_token' => $csrf, 'email' => $email, 'password' => $pw]),
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    curl_exec($ch);
    curl_close($ch);
    return $cookie;
}

function fetchHttp(string $url, ?string $cookie = null): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    if ($cookie) curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => (string)$body];
}

echo "=================================================================\n";
echo "  CREATORTRUST — CREATOR DASHBOARD STEP 1 VERIFICATION SUITE\n";
echo "=================================================================\n\n";

$creatorCookie = loginCookie('sarah_creates@creator.io');
$brandCookie   = loginCookie('techpulse@brand.io');
$adminCookie   = loginCookie('admin@creatortrust.io');

$dashRes = fetchHttp("{$baseUrl}/dashboard.php", $creatorCookie);
$html = $dashRes['body'];

ctest("1. Creator dashboard.php returns HTTP 200 cleanly", $dashRes['code'] === 200 && !preg_match('/(Fatal error|Warning|Notice):/i', $html));
ctest("2. Creator shell uses creator.css & Deep Navy/White/Blue-Gray classes", str_contains($html, 'assets/css/creator.css') && str_contains($html, 'creator-shell-body') && str_contains($html, 'crt-topbar'));

$cssRes = fetchHttp("{$baseUrl}/assets/css/creator.css");
ctest("3. assets/css/creator.css loads HTTP 200 with required palette", $cssRes['code'] === 200 && str_contains($cssRes['body'], '#061A38') && str_contains($cssRes['body'], '#EDF3FB') && str_contains($cssRes['body'], '#F2B705'));

// Check exact 12 ordered sidebar items
$expectedSidebar = [
    'Overview',
    'Discover Campaigns',
    'My Applications',
    'Brand Invitations',
    'My Collaborations',
    'Content &amp; Deliverables',
    'Earnings &amp; Escrow',
    'Content Verification',
    'Disputes',
    'Notifications',
    'My Profile &amp; Portfolio',
    'Settings',
];
$sidebarPos = strpos($html, 'id="appSidebar"');
$sidebarHtml = $sidebarPos !== false ? substr($html, $sidebarPos, 15000) : '';
$inOrder = true;
$lastIdx = -1;
foreach ($expectedSidebar as $label) {
    $pos = strpos($sidebarHtml, "<span>{$label}</span>");
    if ($pos === false || $pos <= $lastIdx) {
        $inOrder = false;
        break;
    }
    $lastIdx = $pos;
}
ctest("4. Sidebar contains all 12 Creator items in exact required order", $inOrder);

// Check all 12 sidebar href targets return HTTP 200
preg_match_all('/<nav class="sidebar-nav">(.*?)<\/nav>/is', $sidebarHtml, $navMatch);
preg_match_all('/href="([^"]+)"/', $navMatch[1][0] ?? '', $hrefs);
$allNavOk = !empty($hrefs[1]);
$testedCount = 0;
foreach ($hrefs[1] as $href) {
    if (str_contains($href, 'logout.php')) continue;
    $res = fetchHttp($href, $creatorCookie);
    $testedCount++;
    if ($res['code'] !== 200 || preg_match('/(Fatal error|Warning|Notice):/i', $res['body'])) {
        $allNavOk = false;
        echo "   Bad nav route: {$href} -> HTTP {$res['code']}\n";
    }
}
ctest("5. All {$testedCount} Creator sidebar links resolve HTTP 200 without PHP errors", $allNavOk);

// Welcome Banner & Photography
$imgRes = fetchHttp("{$baseUrl}/assets/images/creator-workspace.jpg");
ctest("6. Welcome banner includes greeting, subtitle, creator-workspace.jpg & excludes Admin hero image",
    str_contains($html, 'Welcome back,') &&
    str_contains($html, 'Manage your campaigns, collaborations and earnings in one place.') &&
    str_contains($html, 'assets/images/creator-workspace.jpg') &&
    !str_contains($html, 'hero-collab.jpg') &&
    $imgRes['code'] === 200
);

// Real MySQL stats check against DemoDataService::getCreatorOverviewData(4)
$dbData = DemoDataService::getCreatorOverviewData(4);
ctest("7. KPI card 'Available Campaigns' matches live DB count", str_contains($html, 'Available Campaigns') && str_contains($html, (string)$dbData['available_campaigns']), "val={$dbData['available_campaigns']}");
ctest("8. KPI card 'Active Collaborations' matches live DB count", str_contains($html, 'Active Collaborations') && str_contains($html, (string)$dbData['active_collaborations']), "val={$dbData['active_collaborations']}");
ctest("9. KPI card 'Total Earnings (₹)' matches live DB total", str_contains($html, 'Total Earnings (₹)') && str_contains($html, formatINR($dbData['total_earnings'])), formatINR($dbData['total_earnings']));
ctest("10. KPI card 'Pending Deliverables' matches live DB count", str_contains($html, 'Pending Deliverables') && str_contains($html, (string)$dbData['pending_deliverables']), "val={$dbData['pending_deliverables']}");

// Sections A-D
ctest("11. Sections A-D headings & Quick Actions rendered",
    str_contains($html, 'Recent Campaigns') &&
    str_contains($html, 'Recent Activity') &&
    str_contains($html, 'Pending Tasks') &&
    str_contains($html, 'Quick Actions') &&
    str_contains($html, 'View Applications') &&
    str_contains($html, 'View Collaborations')
);

// Isolation check: Brand & Admin untouched
$brandDash = fetchHttp("{$baseUrl}/dashboard.php", $brandCookie);
$adminDash = fetchHttp("{$baseUrl}/admin.php", $adminCookie);
ctest("12. Brand & Admin dashboards remain completely unaffected",
    $brandDash['code'] === 200 &&
    !str_contains($brandDash['body'], 'creator-shell-body') &&
    str_contains($brandDash['body'], 'BRAND PERSPECTIVE') &&
    $adminDash['code'] === 200 &&
    !str_contains($adminDash['body'], 'creator-shell-body')
);

@unlink($creatorCookie);
@unlink($brandCookie);
@unlink($adminCookie);

echo "\n=================================================================\n";
echo "  SUMMARY: Passed={$pass}, Failed={$fail}\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
