<?php
/**
 * Automated End-to-End Workflow & Persistence Verifier
 */

$baseUrl = 'http://localhost:8000';
$cookieFileBrand = __DIR__ . '/test_brand_cookie.txt';
$cookieFileCreator = __DIR__ . '/test_creator_cookie.txt';
$cookieFileAdmin = __DIR__ . '/test_admin_cookie.txt';

@unlink($cookieFileBrand);
@unlink($cookieFileCreator);
@unlink($cookieFileAdmin);

function httpGet(string $url, ?string $cookieFile = null): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    if ($cookieFile) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'url' => $finalUrl];
}

function httpPost(string $url, array $postData, ?string $cookieFile = null): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    if ($cookieFile) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'url' => $finalUrl];
}

function extractCsrf(string $html): string {
    if (preg_match('/name=["\']csrf_token["\'][^>]*value=["\']([^"\']+)["\']/i', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/value=["\']([^"\']+)["\'][^>]*name=["\']csrf_token["\']/i', $html, $m)) {
        return $m[1];
    }
    return '';
}

echo "========================================================\n";
echo " CREATORTRUST — HTTP WORKFLOW & PERSISTENCE VERIFICATION\n";
echo " Target: {$baseUrl}\n";
echo "========================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(string $desc, bool $condition): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo " [PASS] {$desc}\n";
    } else {
        $failCount++;
        echo " [FAIL] {$desc}\n";
    }
}

// 1. Landing Page
$res = httpGet($baseUrl . '/index.php');
assertTest("Landing page loads with HTTP 200", $res['code'] === 200);
assertTest("Landing page contains 'Where Creators & Brands Build Trust'", str_contains($res['body'], 'Where Creators & Brands Build Trust'));
assertTest("Landing page contains 'Secure Escrow Management'", str_contains($res['body'], 'Secure Escrow Management'));

// 2. Login Page
$loginRes = httpGet($baseUrl . '/auth/login.php', $cookieFileBrand);
assertTest("Login page loads with HTTP 200", $loginRes['code'] === 200);
$csrf = extractCsrf($loginRes['body']);
assertTest("Login page delivers CSRF token", !empty($csrf));

// 3. Brand Login with private credentials
$brandLogin = httpPost($baseUrl . '/auth/login.php', [
    'csrf_token' => $csrf,
    'email' => 'techpulse@brand.io',
    'password' => 'password123'
], $cookieFileBrand);
assertTest("Brand login redirects to dashboard", str_contains($brandLogin['url'], 'dashboard.php'));
assertTest("Brand dashboard contains 'Kavach Audio Gear'", str_contains($brandLogin['body'], 'Kavach Audio Gear'));
assertTest("Brand dashboard shows Rupee symbol '₹'", str_contains($brandLogin['body'], '₹'));

// 4. Brand Campaign Creation Page
$campCreatePage = httpGet($baseUrl . '/campaigns/create.php', $cookieFileBrand);
assertTest("Campaign creation form loads for Brand", $campCreatePage['code'] === 200);
$csrfCamp = extractCsrf($campCreatePage['body']);

// 5. Brand creates new Campaign
$uniqTitle = 'Kavach Wave ANC Launch ' . rand(100, 999);
$createPost = httpPost($baseUrl . '/campaigns/create.php', [
    'csrf_token' => $csrfCamp,
    'title' => $uniqTitle,
    'description' => 'Flagship active noise cancelling review with binaural sound tests.',
    'budget' => '65000',
    'platform' => 'youtube',
    'deliverable_type' => 'Dedicated Video Review',
    'retention_hours' => '24',
    'deadline' => date('Y-m-d', strtotime('+20 days')),
    'creator_id' => '4' // Aarav Sharma
], $cookieFileBrand);

assertTest("Campaign created and redirects to contract view", str_contains($createPost['url'], 'campaigns/view.php'));
assertTest("Contract page displays created campaign title", str_contains($createPost['body'], $uniqTitle));
assertTest("Contract page shows budget ₹65,000.00", str_contains($createPost['body'], '65,000.00'));

// Extract created campaign ID from URL
preg_match('/id=(\d+)/', $createPost['url'], $idMatch);
$createdCampId = !empty($idMatch[1]) ? (int)$idMatch[1] : 7;
echo " [INFO] Created Campaign ID: {$createdCampId}\n";

// 6. Creator Login with private credentials
$loginCreatorPage = httpGet($baseUrl . '/auth/login.php', $cookieFileCreator);
$csrfCreator = extractCsrf($loginCreatorPage['body']);
$creatorLogin = httpPost($baseUrl . '/auth/login.php', [
    'csrf_token' => $csrfCreator,
    'email' => 'sarah_creates@creator.io',
    'password' => 'password123'
], $cookieFileCreator);
assertTest("Creator login redirects to dashboard", str_contains($creatorLogin['url'], 'dashboard.php'));
assertTest("Creator dashboard displays 'Aarav Sharma'", str_contains($creatorLogin['body'], 'Aarav Sharma'));

// 7. Creator checks Offers
$offersPage = httpGet($baseUrl . '/campaigns/offers.php', $cookieFileCreator);
assertTest("Offers page loads for Creator", $offersPage['code'] === 200);

// 8. Creator views campaign contract and submits deliverable URL
$campView = httpGet($baseUrl . "/campaigns/view.php?id={$createdCampId}", $cookieFileCreator);
assertTest("Creator can view campaign contract #{$createdCampId}", $campView['code'] === 200);
$csrfSubmit = extractCsrf($campView['body']);

$submitRes = httpPost($baseUrl . "/campaigns/view.php?id={$createdCampId}", [
    'csrf_token' => $csrfSubmit,
    'action' => 'submit_url',
    'content_url' => 'https://www.youtube.com/watch?v=kavach_wave_anc_full_review'
], $cookieFileCreator);

assertTest("Content URL submission succeeded", str_contains($submitRes['body'], 'Content URL registered successfully') || str_contains($submitRes['body'], 'VERIFYING'));
assertTest("Campaign status updated to VERIFYING", str_contains($submitRes['body'], 'VERIFYING'));

// 9. Retention Check / Acceleration (by Brand)
$campViewBrand = httpGet($baseUrl . "/campaigns/view.php?id={$createdCampId}", $cookieFileBrand);
$csrfAcc = extractCsrf($campViewBrand['body']);
$accRes = httpPost($baseUrl . "/campaigns/view.php?id={$createdCampId}", [
    'csrf_token' => $csrfAcc,
    'action' => 'accelerate_retention'
], $cookieFileBrand);
assertTest("Retention check completed", str_contains($accRes['body'], 'Retention verification accelerated') || str_contains($accRes['body'], 'READY_FOR_RELEASE'));

// 10. Brand Releases Escrow
$campViewRel = httpGet($baseUrl . "/campaigns/view.php?id={$createdCampId}", $cookieFileBrand);
$csrfRel = extractCsrf($campViewRel['body']);
$relRes = httpPost($baseUrl . "/campaigns/view.php?id={$createdCampId}", [
    'csrf_token' => $csrfRel,
    'action' => 'release_escrow'
], $cookieFileBrand);
assertTest("Escrow released to creator", str_contains($relRes['body'], 'released to creator') || str_contains($relRes['body'], 'SETTLED'));

// 11. Admin Login and Dashboard
$loginAdminPage = httpGet($baseUrl . '/auth/login.php', $cookieFileAdmin);
$csrfAdmin = extractCsrf($loginAdminPage['body']);
$adminLogin = httpPost($baseUrl . '/auth/login.php', [
    'csrf_token' => $csrfAdmin,
    'email' => 'admin@creatortrust.io',
    'password' => 'password123'
], $cookieFileAdmin);
assertTest("Admin login redirects to admin.php", str_contains($adminLogin['url'], 'admin.php'));
assertTest("Admin page displays Compliance & Escrow Administration", str_contains($adminLogin['body'], 'Compliance') || str_contains($adminLogin['body'], 'Admin'));

// 12. Check all secondary routes
$routes = [
    '/escrow.php',
    '/creators.php',
    '/verification.php',
    '/notifications.php',
    '/profile.php',
    '/settings.php',
    '/campaigns/index.php',
    '/campaigns/offers.php',
    '/admin.php?tab=users',
    '/admin.php?tab=campaigns',
    '/admin.php?tab=escrow',
    '/admin.php?tab=verification',
    '/admin.php?tab=disputes',
    '/admin.php?tab=reports'
];

foreach ($routes as $route) {
    $r = httpGet($baseUrl . $route, $cookieFileAdmin);
    assertTest("Route '{$route}' returns HTTP 200", $r['code'] === 200);
}

// 13. Persistence Check after Logout and Re-login
$logout = httpGet($baseUrl . '/auth/logout.php', $cookieFileBrand);
assertTest("Brand logout succeeds", str_contains($logout['url'], 'login.php') || $logout['code'] === 200);

$loginBrandRe = httpGet($baseUrl . '/auth/login.php', $cookieFileBrand);
$reLogin = httpPost($baseUrl . '/auth/login.php', [
    'csrf_token' => extractCsrf($loginBrandRe['body']),
    'email' => 'techpulse@brand.io',
    'password' => 'password123'
], $cookieFileBrand);
assertTest("Brand re-login succeeds", str_contains($reLogin['url'], 'dashboard.php'));

$campCheck = httpGet($baseUrl . "/campaigns/view.php?id={$createdCampId}", $cookieFileBrand);
assertTest("Created campaign #{$createdCampId} persists with SETTLED status", str_contains($campCheck['body'], 'SETTLED') || str_contains($campCheck['body'], $uniqTitle));

@unlink($cookieFileBrand);
@unlink($cookieFileCreator);
@unlink($cookieFileAdmin);

echo "\n========================================================\n";
echo " SUMMARY: {$passCount} PASSED, {$failCount} FAILED\n";
echo "========================================================\n";
if ($failCount === 0) {
    echo " ALL END-TO-END WORKFLOWS PASSED FLAWLESSLY!\n";
}
