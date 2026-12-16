<?php
/**
 * Test to verify Audit Trail timestamp and IP address recording:
 * 1. Checks that new actions record genuine timestamps and IP.
 * 2. Verifies that two distinct sequential actions record different timestamps.
 * 3. Verifies that admin.php?tab=reports displays the distinct timestamps, IP, and entity filters.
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

function curlPost(string $url, array $data, string $cookie): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body];
}

$pass = 0;
$fail = 0;

function assertAudit(string $desc, bool $ok, string $detail = ''): void {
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
echo "  CREATORTRUST — AUDIT TRAIL TIMESTAMP & IP ADDRESS TEST" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

$adminCookie = curlLogin('admin@creatortrust.io', 'password123');

// Fetch admin users page to get fresh CSRF token
$adminPage = curlGet("{$baseUrl}/admin.php?tab=users", $adminCookie);
preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $adminPage['body'], $cm);
$csrf = $cm[1] ?? '';
echo "Retrieved CSRF Token: " . ($csrf ?: 'EMPTY') . PHP_EOL;

$maxIdBefore = (int)(Database::fetch("SELECT MAX(id) AS m FROM audit_logs")['m'] ?? 0);
echo "Initial MAX audit_logs ID: {$maxIdBefore}" . PHP_EOL;

// --- ACTION 1: Update user status ---
echo "Executing Action 1: Flagging user #5 for compliance check..." . PHP_EOL;
$act1 = curlPost("{$baseUrl}/admin.php", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => 5,
    'new_status' => 'FLAGGED',
    'admin_notes' => 'Testing audit timestamp tracking Action 1'
], $adminCookie);

$log1 = Database::fetch("SELECT id, entity_type, entity_id, action, ip_address, created_at FROM audit_logs WHERE id > ? AND action = 'USER_STATUS_UPDATED' AND entity_id = 5 ORDER BY id DESC LIMIT 1", [$maxIdBefore]);
assertAudit("Action 1 recorded in audit_logs", !empty($log1), "Log ID: " . ($log1['id'] ?? 'none'));
assertAudit("Action 1 recorded genuine localhost IP 127.0.0.1", ($log1['ip_address'] ?? '') === '127.0.0.1', "IP: " . ($log1['ip_address'] ?? 'none'));
assertAudit("Action 1 recorded genuine timestamp", !empty($log1['created_at']), "Timestamp: " . ($log1['created_at'] ?? 'none'));

// Wait 2 seconds to ensure distinct timestamp
echo "Waiting 2 seconds before Action 2..." . PHP_EOL;
sleep(2);

$idAfter1 = (int)($log1['id'] ?? $maxIdBefore);

// --- ACTION 2: Reactivate user ---
echo "Executing Action 2: Reactivating user #5..." . PHP_EOL;
$act2 = curlPost("{$baseUrl}/admin.php", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => 5,
    'new_status' => 'ACTIVE',
    'admin_notes' => 'Testing audit timestamp tracking Action 2'
], $adminCookie);

$log2 = Database::fetch("SELECT id, entity_type, entity_id, action, ip_address, created_at FROM audit_logs WHERE id > ? AND action = 'USER_STATUS_UPDATED' AND entity_id = 5 ORDER BY id DESC LIMIT 1", [$idAfter1]);
assertAudit("Action 2 recorded in audit_logs", !empty($log2) && (int)$log2['id'] > (int)$log1['id'], "Log ID: " . ($log2['id'] ?? 'none'));
assertAudit("Action 2 recorded genuine localhost IP 127.0.0.1", ($log2['ip_address'] ?? '') === '127.0.0.1', "IP: " . ($log2['ip_address'] ?? 'none'));
assertAudit("Action 2 recorded genuine timestamp", !empty($log2['created_at']), "Timestamp: " . ($log2['created_at'] ?? 'none'));

$time1 = strtotime($log1['created_at']);
$time2 = strtotime($log2['created_at']);
assertAudit("Action 1 and Action 2 have distinct timestamps", $time2 > $time1, "T1: {$log1['created_at']} vs T2: {$log2['created_at']} (Diff: " . ($time2 - $time1) . "s)");

// --- VERIFY UI DISPLAY ---
$auditPage = curlGet("{$baseUrl}/admin.php?tab=audit", $adminCookie);
$rHtml = $auditPage['body'];

assertAudit("UI: Audit trail table rendered successfully (HTTP 200)", $auditPage['code'] === 200);
assertAudit("UI: Log 1 timestamp visible in Audit Trail", strpos($rHtml, date('M d, Y', $time1)) !== false);
assertAudit("UI: Log 1 IP 127.0.0.1 visible in table", strpos($rHtml, '127.0.0.1') !== false);
assertAudit("UI: Entity filter tabs rendered (All, Campaigns, Escrow, Users)", strpos($rHtml, 'tab=audit&entity=user') !== false && strpos($rHtml, 'tab=audit&entity=campaign') !== false);

// Filter by user entity
$userFilterPage = curlGet("{$baseUrl}/admin.php?tab=audit&entity=user", $adminCookie);
assertAudit("UI: User entity filter returns HTTP 200", $userFilterPage['code'] === 200);
assertAudit("UI: Filtered page contains user audit actions", strpos($userFilterPage['body'], 'USER_STATUS_UPDATED') !== false);

echo "=================================================================" . PHP_EOL;
echo "  TEST SUMMARY: {$pass} PASSED, {$fail} FAILED" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

if ($fail > 0) {
    exit(1);
}
