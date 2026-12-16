<?php
/**
 * Verification Suite for CreatorTrust Registration Page Redesign & Role Creation
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

$baseUrl = "http://localhost:8000";
$pass = 0;
$fail = 0;

function check(string $desc, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        echo " [PASS] {$desc}" . ($detail ? " ({$detail})" : "") . PHP_EOL;
        $pass++;
    } else {
        echo " [FAIL] {$desc}" . ($detail ? " -- {$detail}" : "") . PHP_EOL;
        $fail++;
    }
}

function testRegisterRole(string $role, string $email, string $name, string $platform): void {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_reg_test_');

    $ch = curl_init("{$baseUrl}/auth/register.php?role={$role}");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    $html = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    check("GET /auth/register.php?role={$role} returns HTTP 200", $code === 200);
    if ($role === 'brand') {
        check("?role=brand preselects Brand / Sponsor card",
            preg_match('/class="ct-role-card active" id="roleCardBrand"/', $html) === 1 &&
            preg_match('/value="brand" checked/', $html) === 1
        );
    } else {
        check("?role=creator preselects Content Creator card",
            preg_match('/class="ct-role-card active" id="roleCardCreator"/', $html) === 1 &&
            preg_match('/value="creator" checked/', $html) === 1
        );
    }

    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m);
    $csrf = $m[1] ?? '';

    $ch = curl_init("{$baseUrl}/auth/register.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'csrf_token' => $csrf,
        'role' => $role,
        'name' => $name,
        'email' => $email,
        'platform' => $platform,
        'handle' => '@' . strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $name)),
        'password' => 'SecretPass123!',
        'password_confirm' => 'SecretPass123!',
    ]));
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_exec($ch);
    $postCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $redirectUrl = curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '';
    curl_close($ch);

    check("POST registration for {$role} redirects to /dashboard.php?welcome=1",
        $postCode === 302 && str_contains($redirectUrl, '/dashboard.php?welcome=1'),
        "HTTP {$postCode}, Location: {$redirectUrl}"
    );

    $dbUser = Database::fetch("SELECT id, email, role, platform FROM users WHERE email = ? LIMIT 1", [$email]);
    check("Registered {$role} user persisted in MySQL with exact role",
        !empty($dbUser) && ($dbUser['role'] ?? '') === $role && ($dbUser['platform'] ?? '') === $platform,
        "DB ID: " . ($dbUser['id'] ?? 'none')
    );

    if (!empty($dbUser['id'])) {
        Database::execute("DELETE FROM audit_logs WHERE entity_type = 'user' AND entity_id = ?", [(int)$dbUser['id']]);
        Database::execute("DELETE FROM users WHERE id = ?", [(int)$dbUser['id']]);
    }
    @unlink($cookie);
}

echo "=================================================================" . PHP_EOL;
echo "  CREATORTRUST — REGISTRATION PAGE REDESIGN & ROLE TESTS" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

$ch = curl_init("{$baseUrl}/auth/register.php");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$regHtml = curl_exec($ch);
$regCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

check("Registration page returns HTTP 200", $regCode === 200);
check("No PHP errors or warnings on registration page", !preg_match('/(Fatal error|Parse error|Warning|Notice):/i', $regHtml));
check("Links landing.css Navy & Gold theme (ct-auth-body, ct-auth-card, ct-role-card)",
    str_contains($regHtml, 'assets/css/landing.css') &&
    str_contains($regHtml, 'class="ct-auth-body"') &&
    str_contains($regHtml, 'class="ct-auth-card"')
);
check("Displays CreatorTrust logo, gold Trust highlight, and tagline",
    str_contains($regHtml, 'Creator<span>Trust</span>') &&
    str_contains($regHtml, 'Where Creators &amp; Brands Build Trust')
);
check("Displays heading 'Create Your Account' and subtitle",
    str_contains($regHtml, 'Create Your Account') &&
    str_contains($regHtml, 'Join the trusted sponsorship ecosystem for brands and creators.')
);
check("Preserves all 6 fields, csrf_token, platform options, and submit button",
    str_contains($regHtml, 'name="csrf_token"') &&
    str_contains($regHtml, 'name="role"') &&
    str_contains($regHtml, 'name="name"') &&
    str_contains($regHtml, 'name="email"') &&
    str_contains($regHtml, 'name="platform"') &&
    str_contains($regHtml, 'name="handle"') &&
    str_contains($regHtml, 'name="password"') &&
    str_contains($regHtml, 'name="password_confirm"') &&
    str_contains($regHtml, 'Complete Registration &rarr;')
);
check("Preserves Login link 'Sign in here' and Back to CreatorTrust Home link",
    str_contains($regHtml, '/auth/login.php') &&
    str_contains($regHtml, 'Sign in here') &&
    str_contains($regHtml, 'Back to CreatorTrust Home')
);

$ts = time();
testRegisterRole('creator', "verify_creator_{$ts}@example.com", 'Test Creator Person', 'youtube');
testRegisterRole('brand', "verify_brand_{$ts}@example.com", 'Test Brand Studio', 'multi');

echo "=================================================================" . PHP_EOL;
echo "  SUMMARY: {$pass} PASSED, {$fail} FAILED" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

if ($fail > 0) {
    exit(1);
}
