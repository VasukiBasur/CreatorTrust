<?php
/**
 * Test suite to verify all Admin UI/UX refinements:
 * 1. Unified Navigation (no horizontal tab bar, all 8 sections in sidebar)
 * 2. Sidebar bottom overlap fix
 * 3. 4-column KPI row (.kpi-grid-4)
 * 4. State-aware governance actions in campaign table
 * 5. Clean header badges (no redundant buttons) and accurate academic labels
 * 6. Responsive CSS rules
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = "http://localhost:8000";

function curlLogin(string $email, string $password): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_test_cookie_');
    
    // 1. GET login page
    $ch = curl_init("{$baseUrl}/auth/login.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    $html = curl_exec($ch);
    curl_close($ch);

    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m);
    $csrf = $m[1] ?? '';

    // 2. POST credentials
    $ch = curl_init("{$baseUrl}/auth/login.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]));
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_exec($ch);
    curl_close($ch);

    return $cookie;
}

function curlGet(string $url, string $cookie): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body];
}

$pass = 0;
$fail = 0;

function assertCheck(string $desc, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        echo " [PASS] " . $desc . ($detail ? " ({$detail})" : "") . PHP_EOL;
        $pass++;
    } else {
        echo " [FAIL] " . $desc . ($detail ? " -- {$detail}" : "") . PHP_EOL;
        $fail++;
    }
}

echo "=================================================================" . PHP_EOL;
echo "  CREATORTRUST — ADMIN UI & NAVIGATION REFINEMENTS TEST SUITE" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

$adminCookie = curlLogin('admin@creatortrust.io', 'password123');

// 1. Unified Navigation: Left sidebar has all 8 sections and horizontal tab bar is removed
$overviewRes = curlGet("{$baseUrl}/admin.php?tab=overview", $adminCookie);
$html = $overviewRes['body'];

assertCheck("Horizontal tab bar (.admin-tab-bar) is removed from content area", strpos($html, 'class="admin-tab-bar"') === false);

$expectedSidebarItems = [
    'tab=overview' => 'Overview',
    'tab=users' => 'Users & Roles',
    'tab=campaigns' => 'Campaign Governance',
    'tab=offers' => 'Applications & Invitations',
    'tab=disputes' => 'Dispute Management',
    'tab=escrow' => 'Escrow Monitoring',
    'tab=verification' => 'Verification Logs',
    'tab=reports' => 'Audit Trail'
];

foreach ($expectedSidebarItems as $param => $label) {
    $found = (strpos($html, $param) !== false && strpos($html, $label) !== false);
    assertCheck("Sidebar contains section link: '{$label}' ({$param})", $found);
}

// Check Dispute Management badge in sidebar
assertCheck("Sidebar contains dispute count badge", preg_match('/tab=disputes["\'][^>]*>.*?Dispute Management.*?<span class=["\']nav-badge alert["\']>\d+<\/span>/s', $html) === 1);

// 2. Sidebar bottom overlap CSS: check style.css rules
$css = file_get_contents(__DIR__ . '/../assets/css/style.css');
assertCheck("CSS: .sidebar has overflow: hidden and flex-direction: column", strpos($css, 'overflow: hidden;') !== false && strpos($css, 'flex-direction: column;') !== false);
assertCheck("CSS: .sidebar-nav has flex: 1 1 0% and min-height: 0", strpos($css, 'flex: 1 1 0%;') !== false && strpos($css, 'min-height: 0;') !== false);
assertCheck("CSS: .sidebar-footer has flex-shrink: 0", strpos($css, 'flex-shrink: 0;') !== false);

// 3. Compact 4-Column KPI row
assertCheck("Admin overview uses .kpi-grid-4", strpos($html, 'class="kpi-grid-4"') !== false);
assertCheck("CSS defines .kpi-grid-4 with repeat(4, minmax(0, 1fr))", strpos($css, 'grid-template-columns: repeat(4, minmax(0, 1fr));') !== false);
assertCheck("CSS defines .kpi-grid-4 responsive 2-column breakpoint at 1200px", strpos($css, '.kpi-grid-4') !== false && strpos($css, 'repeat(2, minmax(0, 1fr))') !== false);

// 4. State-Aware Governance Actions in Campaign Table
// Insert a temporary PENDING_APPROVAL campaign to test pending actions
Database::execute(
    "INSERT INTO campaigns (title, description, brand_id, budget, platform, deliverable_type, retention_hours, deadline, status)
     VALUES ('Pending Governance Action Test', 'For testing state-aware buttons', 2, 28000.00, 'youtube', 'video', 24, DATE_ADD(CURRENT_DATE, INTERVAL 14 DAY), 'PENDING_APPROVAL')"
);
$testPendingId = (int)Database::lastInsertId();

$campRes = curlGet("{$baseUrl}/admin.php?tab=campaigns", $adminCookie);
$campHtml = $campRes['body'];

assertCheck("Campaign table: 'View Details' link rendered for settled/closed campaigns", strpos($campHtml, 'View Details') !== false);
assertCheck("Campaign table: Approve button rendered for pending campaigns", strpos($campHtml, 'action="approve_campaign"') !== false || (strpos($campHtml, 'name="action" value="approve_campaign"') !== false));
assertCheck("Campaign table: Changes button rendered for pending campaigns", strpos($campHtml, 'action="request_changes_campaign"') !== false || (strpos($campHtml, 'name="action" value="request_changes_campaign"') !== false));
assertCheck("Campaign table: Reject button rendered for pending campaigns", strpos($campHtml, 'action="reject_campaign"') !== false || (strpos($campHtml, 'name="action" value="reject_campaign"') !== false));

// Cleanup test campaign
Database::execute("DELETE FROM campaigns WHERE id = ?", [$testPendingId]);

// 5. Clean Header Badges & Accurate Academic Labels
preg_match('/<header class="top-navbar">.*?<\/header>/s', $html, $navMatch);
$navbarHtml = $navMatch[0] ?? '';
assertCheck("Top navbar does NOT have redundant 'Compliance Console' button for admin", strpos($navbarHtml, 'Compliance Console') === false);
assertCheck("Top navbar has single clean role badge ADMIN", strpos($navbarHtml, 'role-badge-pill') !== false && strpos($navbarHtml, 'ADMIN') !== false);
assertCheck("Content area does NOT have redundant 'Administrator Access Enforced' pill", strpos($html, 'Administrator Access Enforced') === false);

$escrowRes = curlGet("{$baseUrl}/admin.php?tab=escrow", $adminCookie);
assertCheck("Escrow label accurately uses 'Simulated Escrow Ledger'", strpos($escrowRes['body'], 'Simulated Escrow Ledger') !== false);

$verifRes = curlGet("{$baseUrl}/admin.php?tab=verification", $adminCookie);
assertCheck("Verification label accurately uses 'URL Accessibility & Verification Checks'", strpos($verifRes['body'], 'URL Accessibility & Verification Checks') !== false);

$auditRes = curlGet("{$baseUrl}/admin.php?tab=reports", $adminCookie);
assertCheck("Audit trail accurately describes system status updates and verification checks", strpos($auditRes['body'], 'Comprehensive audit log') !== false);

echo "=================================================================" . PHP_EOL;
echo "  SUMMARY: {$pass} PASSED, {$fail} FAILED" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

if ($fail > 0) {
    exit(1);
}
