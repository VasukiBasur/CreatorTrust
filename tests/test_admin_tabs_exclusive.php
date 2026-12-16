<?php
/**
 * Test to verify exclusive single-page section switching for all 8 Admin tabs.
 */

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

$adminCookie = curlLogin('admin@creatortrust.io', 'password123');

function checkTab(string $tab, string $expectedHeading, array $forbiddenSnippets): bool {
    global $baseUrl, $adminCookie;
    $url = "{$baseUrl}/admin.php?tab={$tab}";
    $res = curlGet($url, $adminCookie);
    $code = $res['code'];
    $body = $res['body'];

    if ($code !== 200) {
        echo " [FAIL] Tab '{$tab}' returned HTTP {$code}" . PHP_EOL;
        return false;
    }

    if (strpos($body, $expectedHeading) === false) {
        echo " [FAIL] Tab '{$tab}' missing expected heading: '{$expectedHeading}'" . PHP_EOL;
        return false;
    }

    foreach ($forbiddenSnippets as $forbid) {
        if (strpos($body, $forbid) !== false) {
            echo " [FAIL] Tab '{$tab}' contains forbidden snippet: '{$forbid}'" . PHP_EOL;
            return false;
        }
    }

    echo " [PASS] Tab '{$tab}': Rendered exclusively with '{$expectedHeading}' and 0 overview leakages." . PHP_EOL;
    return true;
}

echo "=================================================================" . PHP_EOL;
echo "  TESTING ADMIN TABS EXCLUSIVE SECTION SWITCHING" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

$allPassed = true;

// 1. Overview Tab: Has Executive Summary and KPI cards, no other tab full tables
$allPassed = checkTab('overview', 'Platform Compliance & Executive Overview', [
    'Platform Users & Role Assignments',
    'Campaign Monitoring & Governance',
    'Escrow Ledger & Simulated Financial Transactions'
]) && $allPassed;

// 2. Users Tab: Has Users table, NO overview KPI cards
$allPassed = checkTab('users', 'Platform Users & Role Assignments', [
    'Total Escrow Volume',
    'Platform Compliance & Executive Overview',
    'Campaign Monitoring & Governance',
    'Dispute Mediation Console'
]) && $allPassed;

// 3. Campaigns Tab: Has Campaigns table, NO overview KPI cards
$allPassed = checkTab('campaigns', 'Campaign Monitoring & Governance', [
    'Total Escrow Volume',
    'Platform Compliance & Executive Overview',
    'Platform Users & Role Assignments',
    'Dispute Mediation Console'
]) && $allPassed;

// 4. Offers Tab: Has Applications table, NO overview KPI cards
$allPassed = checkTab('offers', 'Platform Applications & Brand Invitations', [
    'Total Escrow Volume',
    'Platform Compliance & Executive Overview',
    'Platform Users & Role Assignments',
    'Dispute Mediation Console'
]) && $allPassed;

// 5. Disputes Tab: Has Dispute table, NO overview KPI cards
$allPassed = checkTab('disputes', 'Dispute Mediation Console', [
    'Total Escrow Volume',
    'Platform Compliance & Executive Overview',
    'Platform Users & Role Assignments',
    'Campaign Monitoring & Governance'
]) && $allPassed;

// 6. Escrow Tab: Has Escrow table, NO overview KPI cards
$allPassed = checkTab('escrow', 'Escrow Ledger & Simulated Financial Transactions', [
    'Total Escrow Volume',
    'Platform Compliance & Executive Overview',
    'Dispute Mediation Console',
    'Platform Users & Role Assignments'
]) && $allPassed;

// 7. Verification Tab: Has Verification table, NO overview KPI cards
$allPassed = checkTab('verification', 'Content Verification & Verification Logs', [
    'Total Escrow Volume',
    'Platform Compliance & Executive Overview',
    'Dispute Mediation Console',
    'Platform Users & Role Assignments'
]) && $allPassed;

// 8. Reports Tab: Has Audit Trail table, NO overview KPI cards
$allPassed = checkTab('reports', 'Platform Security & Audit Trail', [
    'Total Escrow Volume',
    'Platform Compliance & Executive Overview',
    'Dispute Mediation Console',
    'Platform Users & Role Assignments'
]) && $allPassed;

echo "=================================================================" . PHP_EOL;
if ($allPassed) {
    echo "  ALL 8 ADMIN TABS PASSED EXCLUSIVE SWITCHING TESTS!" . PHP_EOL;
} else {
    echo "  SOME TESTS FAILED." . PHP_EOL;
    exit(1);
}
echo "=================================================================" . PHP_EOL;
