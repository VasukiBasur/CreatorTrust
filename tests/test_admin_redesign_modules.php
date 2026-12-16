<?php
/**
 * Comprehensive Verification Suite for Redesigned CreatorTrust Admin Dashboard
 * Tests: Navy/White/Light-Blue/Gold theme, Welcome Banner, 8 KPIs, 6 Charts,
 * all 12 exclusive sidebar modules, CSV exports, and backend actions.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

$baseUrl = "http://localhost:8000";
$pass = 0;
$fail = 0;

function assertCheck(string $desc, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        echo " [PASS] {$desc}" . ($detail ? " ({$detail})" : "") . PHP_EOL;
        $pass++;
    } else {
        echo " [FAIL] {$desc}" . ($detail ? " -- {$detail}" : "") . PHP_EOL;
        $fail++;
    }
}

function curlLogin(string $email, string $password): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_adm_red_');
    $ch = curl_init("{$baseUrl}/auth/login.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    $html = curl_exec($ch);
    curl_close($ch);

    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m);
    $csrf = $m[1] ?? '';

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
    $ctype = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '';
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'ctype' => $ctype];
}

echo "=================================================================" . PHP_EOL;
echo "  CREATORTRUST — ADMIN DASHBOARD REDESIGN VERIFICATION SUITE" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

$adminCookie = curlLogin('admin@creatortrust.io', 'password123');

// 1. CSS Theme Verification
$cssRes = curlGet("{$baseUrl}/assets/css/admin.css", $adminCookie);
$css = $cssRes['body'];
assertCheck("assets/css/admin.css loads HTTP 200", $cssRes['code'] === 200);
assertCheck("CSS uses required Navy/Gold/LightBlue/Canvas palette",
    str_contains($css, '#061A38') &&
    str_contains($css, '#F2B705') &&
    str_contains($css, '#DCEAFF') &&
    str_contains($css, '#EDF3FB') &&
    str_contains($css, '#142B49')
);

// 2. Overview Verification
$ovRes = curlGet("{$baseUrl}/admin.php?tab=overview", $adminCookie);
$ov = $ovRes['body'];
assertCheck("Admin Overview returns HTTP 200 without PHP errors",
    $ovRes['code'] === 200 && !preg_match('/(Fatal error|Parse error|Warning|Notice):/i', $ov)
);
assertCheck("Welcome section has heading 'Welcome to CreatorTrust' & CTAs",
    str_contains($ov, 'Welcome to CreatorTrust') &&
    str_contains($ov, 'View Campaigns') &&
    str_contains($ov, 'Review Verifications') &&
    str_contains($ov, 'assets/images/hero-collab.jpg')
);

$expectedKpis = [
    'Total Creators', 'Total Brands', 'Active Campaigns',
    'Pending Verifications', 'Simulated Escrow Balance', 'Open Disputes'
];
foreach ($expectedKpis as $kpi) {
    assertCheck("Overview displays streamlined KPI card: {$kpi}", str_contains($ov, $kpi));
}

$expectedSections = [
    'A. Campaign Activity', 'B. Verification Overview',
    'C. Escrow Overview (Simulated)', 'D. Recent Activity', 'E. Pending Actions'
];
foreach ($expectedSections as $sec) {
    assertCheck("Overview renders focused block: {$sec}", str_contains($ov, $sec));
}
assertCheck("Overview renders Campaign Activity Chart.js canvas: #chartMonthlyCampaigns", str_contains($ov, 'id="chartMonthlyCampaigns"'));
assertCheck("Overview stays uncluttered (does not render removed extra canvases)", !str_contains($ov, 'id="chartMonthlyRefunds"'));

// 3. All 12 Sidebar Modules Exclusive Rendering
$modules = [
    'overview' => 'Welcome to CreatorTrust',
    'users' => 'Platform Users &amp; Role Assignments',
    'campaigns' => 'Campaign Monitoring &amp; Governance',
    'offers' => 'Platform Applications &amp; Brand Invitations',
    'verification' => 'Content Verification &amp; Verification Logs',
    'escrow' => 'Escrow Ledger &amp; Simulated Financial Transactions',
    'refunds' => 'Refund Management &amp; Brand Reimbursement',
    'disputes' => 'Dispute Mediation Console',
    'reports' => 'Platform Reports &amp; Analytics',
    'notifications' => 'Platform &amp; Admin Notifications',
    'audit' => 'Platform Security &amp; Audit Trail',
    'settings' => 'Administrator Settings &amp; Platform Policies'
];

foreach ($modules as $tabKey => $heading) {
    $res = curlGet("{$baseUrl}/admin.php?tab={$tabKey}", $adminCookie);
    $body = $res['body'];
    $clean = !preg_match('/(Fatal error|Parse error|Warning|Notice):/i', $body);
    $hasHeading = str_contains($body, $heading);
    $noOverviewLeak = ($tabKey === 'overview') ? true : !str_contains($body, 'Welcome to CreatorTrust');
    assertCheck("Sidebar module '?tab={$tabKey}' loads HTTP 200, exclusive heading, zero overview leakage",
        $res['code'] === 200 && $clean && $hasHeading && $noOverviewLeak
    );
}

// 4. Visual Evidence & Real Modal Triggers in Sub-Modules (No repeated stock module banners)
$verifRes = curlGet("{$baseUrl}/admin.php?tab=verification", $adminCookie);
assertCheck("Verification module includes 4 checkpoints, Evidence modal trigger, and no repeated stock banner thumb",
    str_contains($verifRes['body'], 'Initial') &&
    str_contains($verifRes['body'], '1h Check') &&
    str_contains($verifRes['body'], '12h Check') &&
    str_contains($verifRes['body'], '24h Final') &&
    str_contains($verifRes['body'], 'admShowRecordModal') &&
    !str_contains($verifRes['body'], 'adm-module-thumb')
);

$usersRes = curlGet("{$baseUrl}/admin.php?tab=users", $adminCookie);
assertCheck("Users module includes Profile detail modal and clean banner",
    str_contains($usersRes['body'], 'admShowRecordModal') && !str_contains($usersRes['body'], 'adm-module-thumb')
);

$escrowRes = curlGet("{$baseUrl}/admin.php?tab=escrow", $adminCookie);
assertCheck("Escrow module includes Receipt modal and clean banner",
    str_contains($escrowRes['body'], 'Simulated Escrow Receipt') && !str_contains($escrowRes['body'], 'adm-module-thumb')
);

// 5. CSV Export & Date Range Filtering Verification
foreach (['campaigns', 'escrow', 'refunds', 'disputes', 'users'] as $exp) {
    $csvRes = curlGet("{$baseUrl}/admin.php?tab=reports&export={$exp}", $adminCookie);
    assertCheck("CSV Export '?tab=reports&export={$exp}' streams text/csv",
        $csvRes['code'] === 200 && str_contains(strtolower($csvRes['ctype']), 'text/csv') && strlen($csvRes['body']) > 20
    );
}
$futureCsv = curlGet("{$baseUrl}/admin.php?tab=reports&export=campaigns&date_from=2099-01-01&date_to=2099-12-31", $adminCookie);
$futureLines = array_filter(explode("\n", trim($futureCsv['body'])));
assertCheck("Date-filtered CSV export respects date_from/date_to range", count($futureLines) === 1);

$repRes = curlGet("{$baseUrl}/admin.php?tab=reports&date_from=2026-01-01&date_to=2026-12-31", $adminCookie);
assertCheck("Reports page renders date filter inputs and analytics canvases",
    str_contains($repRes['body'], 'name="date_from"') &&
    str_contains($repRes['body'], 'id="chartMonthlyCampaigns"') &&
    str_contains($repRes['body'], 'id="chartReportEscrow"') &&
    str_contains($repRes['body'], 'id="chartReportDisputes"')
);

// 6. Backend Safety Checks: Reject without reason blocked + Duplicate escrow release/refund blocked
preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $verifRes['body'], $cm);
$csrf = $cm[1] ?? '';
$ch = curl_init("{$baseUrl}/admin.php?tab=verification");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_COOKIEFILE, $adminCookie);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
    'csrf_token' => $csrf,
    'action' => 'manual_verify_deliverable',
    'campaign_id' => 1,
    'decision' => 'FAILED',
    'review_notes' => ''
]));
$rejectBlank = curl_exec($ch);
curl_close($ch);
assertCheck("Manual deliverable rejection without reason is blocked with validation feedback",
    str_contains($rejectBlank, 'Please enter a rejection reason')
);

require_once __DIR__ . '/../services/DemoDataService.php';
$settledCamp = Database::fetch("SELECT id FROM campaigns WHERE status = 'SETTLED' LIMIT 1");
if ($settledCamp) {
    assertCheck("Duplicate escrow release is prevented transactionally on settled campaign",
        DemoDataService::releaseEscrow((int)$settledCamp['id'], 1) === false
    );
    assertCheck("Refund is prevented transactionally on already settled campaign",
        DemoDataService::refundEscrow((int)$settledCamp['id'], 1, 'Duplicate check') === false
    );
}

@unlink($adminCookie);

echo "=================================================================" . PHP_EOL;
echo "  SUMMARY: {$pass} PASSED, {$fail} FAILED" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

if ($fail > 0) {
    exit(1);
}
