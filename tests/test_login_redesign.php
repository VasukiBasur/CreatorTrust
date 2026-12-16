<?php
/**
 * Verification Suite for CreatorTrust Login Page UI Redesign & Functional Role Routing
 */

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

function testLoginRedirect(string $email, string $password, string $expectedTarget): void {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_login_verify_');

    // GET login page
    $ch = curl_init("{$baseUrl}/auth/login.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    $html = curl_exec($ch);
    curl_close($ch);

    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m);
    $csrf = $m[1] ?? '';

    // POST credentials without following redirect to verify exact redirect location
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
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $redirectUrl = curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '';
    curl_close($ch);

    check("Login redirect for {$email} -> {$expectedTarget}",
        $code === 302 && str_contains($redirectUrl, $expectedTarget),
        "HTTP {$code}, Location: {$redirectUrl}"
    );
    @unlink($cookie);
}

echo "=================================================================" . PHP_EOL;
echo "  CREATORTRUST — LOGIN PAGE REDESIGN & ROLE REDIRECT VERIFICATION" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

// 1. Render & UI checks
$ch = curl_init("{$baseUrl}/auth/login.php");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$loginHtml = curl_exec($ch);
$loginCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

check("Login page returns HTTP 200", $loginCode === 200);
check("No PHP errors or warnings on login page", !preg_match('/(Fatal error|Parse error|Warning|Notice):/i', $loginHtml));
check("Links landing.css Navy & Gold theme", str_contains($loginHtml, 'assets/css/landing.css') && str_contains($loginHtml, 'class="ct-auth-body"'));
check("CSS includes #061A38, #10294C, #F2B705, #B9C5D8",
    ($css = file_get_contents(__DIR__ . '/../assets/css/landing.css')) !== false &&
    str_contains($css, '#061A38') &&
    str_contains($css, '#10294C') &&
    str_contains($css, '#F2B705') &&
    str_contains($css, '#B9C5D8')
);
check("Header shows CreatorTrust logo and tagline",
    str_contains($loginHtml, 'Creator<span>Trust</span>') &&
    str_contains($loginHtml, 'Where Creators &amp; Brands Build Trust')
);
check("Card shows heading 'Welcome Back' and subtitle",
    str_contains($loginHtml, 'Welcome Back') &&
    str_contains($loginHtml, 'Sign in to your CreatorTrust account.')
);
check("Form preserves csrf_token, email, password inputs and submit button",
    str_contains($loginHtml, 'name="csrf_token"') &&
    str_contains($loginHtml, 'name="email"') &&
    str_contains($loginHtml, 'name="password"') &&
    str_contains($loginHtml, 'Sign In &rarr;')
);
check("Password visibility toggle present", str_contains($loginHtml, 'id="togglePasswordBtn"'));
check("Registration link 'Create one free' and home back link intact",
    str_contains($loginHtml, '/auth/register.php') &&
    str_contains($loginHtml, 'Create one free') &&
    str_contains($loginHtml, 'Back to CreatorTrust Home')
);

// 2. Role-based login verification (Admin, Brand, Creator)
testLoginRedirect('admin@creatortrust.io', 'password123', '/admin.php');
testLoginRedirect('techpulse@brand.io', 'password123', '/dashboard.php');
testLoginRedirect('sarah_creates@creator.io', 'password123', '/dashboard.php');

// 3. Invalid password handling check
$cookie = tempnam(sys_get_temp_dir(), 'ct_login_err_');
$ch = curl_init("{$baseUrl}/auth/login.php");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
$html = curl_exec($ch);
curl_close($ch);
preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m);

$ch = curl_init("{$baseUrl}/auth/login.php");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
    'csrf_token' => $m[1] ?? '',
    'email' => 'admin@creatortrust.io',
    'password' => 'wrongpass',
]));
curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
$errBody = curl_exec($ch);
curl_close($ch);
check("Invalid password displays styled error alert", str_contains($errBody, 'ct-auth-alert error') && str_contains($errBody, 'Incorrect password'));
@unlink($cookie);

echo "=================================================================" . PHP_EOL;
echo "  SUMMARY: {$pass} PASSED, {$fail} FAILED" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

if ($fail > 0) {
    exit(1);
}
