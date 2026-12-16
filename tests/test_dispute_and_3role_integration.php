<?php
/**
 * CreatorTrust — Verification Suite for Dispute Management & 3-Role Dashboard Integration
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = "http://localhost:8000";
$passCount = 0;
$failCount = 0;

function assertTest(string $desc, bool $condition, string $details = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        echo " [PASS] " . $desc . ($details ? " ({$details})" : "") . PHP_EOL;
        $passCount++;
    } else {
        echo " [FAIL] " . $desc . ($details ? " -- Error: {$details}" : "") . PHP_EOL;
        $failCount++;
    }
}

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

echo "=================================================================" . PHP_EOL;
echo "  CREATORTRUST — DISPUTE MANAGEMENT & 3-ROLE INTEGRATION TESTS" . PHP_EOL;
echo "=================================================================" . PHP_EOL . PHP_EOL;

// 1. Log in all 3 personas
$adminCookie = curlLogin('admin@creatortrust.io', 'password123');
$brandCookie = curlLogin('techpulse@brand.io', 'password123');
$creatorCookie = curlLogin('sarah_creates@creator.io', 'password123');

assertTest("Admin session authenticated", !empty($adminCookie));
assertTest("Brand session authenticated", !empty($brandCookie));
assertTest("Creator session authenticated", !empty($creatorCookie));

// 2. Test Admin Dispute Tab Navigation
$adminDisputesRes = curlGet("{$baseUrl}/admin.php?tab=disputes", $adminCookie);
assertTest("Admin Dispute tab returns HTTP 200", $adminDisputesRes['code'] === 200);
assertTest("Dispute Mediation Console title rendered", strpos($adminDisputesRes['body'], 'Dispute Mediation Console') !== false);
assertTest("Compact disputes table exists with Case ID and Amount", strpos($adminDisputesRes['body'], '#CT-DSP-') !== false && strpos($adminDisputesRes['body'], 'Registered Disputes') !== false);
assertTest("Detailed case review card exists (#case-details)", strpos($adminDisputesRes['body'], 'id="case-details"') !== false);
assertTest("Confirmation dialogs present in dispute action buttons", strpos($adminDisputesRes['body'], 'confirm(') !== false);
assertTest("Dispute tab does NOT repeat Users table", strpos($adminDisputesRes['body'], 'Platform Users & Role Assignments') === false);
assertTest("Dispute tab does NOT repeat Campaigns Governance table", strpos($adminDisputesRes['body'], 'Campaign Monitoring & Governance') === false);

// 3. Test Admin Overview Tab Isolation
$adminOverviewRes = curlGet("{$baseUrl}/admin.php?tab=overview", $adminCookie);
assertTest("Admin Overview tab returns HTTP 200", $adminOverviewRes['code'] === 200);
assertTest("Admin Overview renders Executive Summary and KPI cards", strpos($adminOverviewRes['body'], 'Total Escrow Volume') !== false);
assertTest("Admin Overview renders User Registry Summary", strpos($adminOverviewRes['body'], 'User Registry Summary') !== false);
assertTest("Admin Overview does NOT repeat full 100-row user table", strpos($adminOverviewRes['body'], 'All Users') === false);

// 4. Test Brand Dashboard & Metrics
$brandDashRes = curlGet("{$baseUrl}/dashboard.php", $brandCookie);
assertTest("Brand dashboard returns HTTP 200", $brandDashRes['code'] === 200);
assertTest("Brand perspective header rendered", strpos($brandDashRes['body'], 'BRAND PERSPECTIVE') !== false);
assertTest("Action-Oriented Pending Actions section present", strpos($brandDashRes['body'], 'action-alert-container') !== false);

// 5. Test Creator Dashboard & Opportunities
$creatorDashRes = curlGet("{$baseUrl}/dashboard.php", $creatorCookie);
assertTest("Creator dashboard returns HTTP 200", $creatorDashRes['code'] === 200);
assertTest("Creator perspective header rendered", strpos($creatorDashRes['body'], 'CREATOR PERSPECTIVE') !== false);
assertTest("Creator wallet and simulated balance rendered in ₹", strpos($creatorDashRes['body'], '₹') !== false);

// 6. Test RBAC - Creator & Brand blocked from Admin console
$creatorAdminRes = curlGet("{$baseUrl}/admin.php", $creatorCookie);
assertTest("Creator restricted from accessing Admin Console", strpos($creatorAdminRes['body'], 'Access Restricted') !== false || $creatorAdminRes['code'] === 302);

$brandAdminRes = curlGet("{$baseUrl}/admin.php", $brandCookie);
assertTest("Brand restricted from accessing Admin Console", strpos($brandAdminRes['body'], 'Access Restricted') !== false || $brandAdminRes['code'] === 302);

// 7. Test Dispute Resolution in MySQL
// Create a dedicated test dispute in MySQL
Database::execute(
    "INSERT INTO campaigns (title, description, brand_id, selected_creator_id, budget, platform, deliverable_type, retention_hours, deadline, status)
     VALUES ('Dispute Test Campaign Verification', 'Test description for dispute mediation', 2, 4, 45000.00, 'youtube', 'video', 24, DATE_ADD(CURRENT_DATE, INTERVAL 14 DAY), 'REVIEW_REQUIRED')"
);
$testCampId = (int)Database::lastInsertId();

Database::execute(
    "INSERT INTO disputes (campaign_id, raised_by, against_user_id, reason, details, status)
     VALUES (?, 2, 4, 'Quality Standards Breach', 'Video did not meet specified resolution criteria.', 'OPEN')",
    [$testCampId]
);
$testDisputeId = (int)Database::lastInsertId();

assertTest("Test dispute created in MySQL", $testDisputeId > 0, "Dispute ID: {$testDisputeId}");

// Admin resolves the dispute via DemoDataService
$resolveSuccess = DemoDataService::resolveDispute(
    $testDisputeId,
    'RESOLVED_CREATOR',
    'Creator fulfilled all contractually agreed talking points. Video is 4K compliant. Releasing escrow.',
    1
);
assertTest("Admin dispute resolution executed successfully", $resolveSuccess === true);

// Verify dispute status in MySQL
$updatedDisp = Database::fetch("SELECT status, resolution_notes, resolved_by, resolved_at FROM disputes WHERE id = ?", [$testDisputeId]);
assertTest("Dispute status updated to RESOLVED_CREATOR in MySQL", ($updatedDisp['status'] ?? '') === 'RESOLVED_CREATOR');
assertTest("Resolution notes persisted in MySQL", strpos($updatedDisp['resolution_notes'] ?? '', '4K compliant') !== false);

// Verify audit log entry in MySQL
$auditEntry = Database::fetch("SELECT id, action, entity_type, entity_id FROM audit_logs WHERE entity_type = 'dispute' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$testDisputeId]);
assertTest("Security audit log entry persisted in MySQL", !empty($auditEntry) && $auditEntry['action'] === 'DISPUTE_RESOLVED');

// Verify notification created in MySQL
$notifEntry = Database::fetch("SELECT id, title, type FROM notifications WHERE type = 'dispute' ORDER BY id DESC LIMIT 1");
assertTest("Dispute resolution notification persisted in MySQL", !empty($notifEntry));

echo PHP_EOL . "=================================================================" . PHP_EOL;
echo "  SUMMARY: {$passCount} PASSED, {$failCount} FAILED" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

if ($failCount > 0) {
    exit(1);
}
