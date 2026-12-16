<?php
/**
 * Verification Suite for Navy & Gold CreatorTrust Public Homepage Redesign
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

function httpGet(string $url, ?string $cookie = null): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    if ($cookie) {
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    }
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body];
}

function curlLogin(string $email, string $password): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_land_');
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

echo "=================================================================" . PHP_EOL;
echo "  CREATORTRUST — NAVY & GOLD HOMEPAGE REDESIGN VERIFICATION" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

$res = httpGet("{$baseUrl}/index.php");
$html = $res['body'];

check("Homepage returns HTTP 200", $res['code'] === 200);
check("No PHP errors or warnings in homepage HTML", !preg_match('/(Fatal error|Parse error|Warning|Notice):/i', $html));

// Stylesheet palette check
$cssRes = httpGet("{$baseUrl}/assets/css/landing.css");
$css = $cssRes['body'];
check("landing.css loads HTTP 200 with Navy (#061A38) & Gold (#F2B705)",
    $cssRes['code'] === 200 && str_contains($css, '#061A38') && str_contains($css, '#F2B705')
);

// All 7 realistic local photographs
$images = [
    'hero-collab.jpg',
    'section-collab.jpg',
    'section-verify.jpg',
    'section-escrow.jpg',
    'section-dispute.jpg',
    'path-brand.jpg',
    'path-creator.jpg'
];
foreach ($images as $img) {
    $imgRes = httpGet("{$baseUrl}/assets/images/{$img}");
    check("Image loads cleanly: assets/images/{$img}", $imgRes['code'] === 200 && strlen($imgRes['body']) > 10000);
    check("HTML references assets/images/{$img}", str_contains($html, "assets/images/{$img}"));
}

// 1. Navbar
check("Navbar has Home, How It Works, For Brands, For Creators, About",
    str_contains($html, 'href="#home"') &&
    str_contains($html, 'href="#how-it-works"') &&
    str_contains($html, 'href="#for-brands"') &&
    str_contains($html, 'href="#for-creators"') &&
    str_contains($html, 'href="#about"')
);
check("Navbar has Login and Get Started links for guest",
    str_contains($html, '/auth/login.php') && str_contains($html, '/auth/register.php')
);
check("Mobile drawer toggle (#landingMobileToggle & #landingMobileDrawer) present",
    str_contains($html, 'id="landingMobileToggle"') && str_contains($html, 'id="landingMobileDrawer"')
);

// 2. Hero
check("Hero has kicker 'SPONSORSHIP ESCROW & CONTENT VERIFICATION'",
    str_contains($html, 'SPONSORSHIP ESCROW &amp; CONTENT VERIFICATION')
);
check("Hero has headline 'Sponsorships Built on Trust.' with gold span",
    str_contains($html, 'Sponsorships Built on <span>Trust.</span>')
);
check("Hero has 'Explore Campaigns' and 'Join CreatorTrust' CTAs",
    str_contains($html, 'Explore Campaigns') && str_contains($html, 'Join CreatorTrust')
);
check("Hero has Escrow & URL Verified floating badges without false live HTTP status claims",
    str_contains($html, 'ESCROW STATUS &mdash; FUNDS PROTECTED') &&
    str_contains($html, 'CONTENT CHECK &mdash; URL VERIFIED') &&
    !str_contains($html, '195ms')
);

// 3. Highlights
check("Trust section has heading 'Designed for Safer Collaborations' and 4 highlights",
    str_contains($html, 'Designed for Safer Collaborations') &&
    str_contains($html, 'Transparent Campaign Agreements') &&
    str_contains($html, 'Content Verification') &&
    str_contains($html, 'Simulated Escrow Protection') &&
    str_contains($html, 'Dispute Resolution')
);

// 4. Alternating Sections A-D
check("Section A..D headings present",
    str_contains($html, 'Collaborations, Without the Uncertainty') &&
    str_contains($html, 'Content Verification That Builds Confidence') &&
    str_contains($html, 'Sponsorship Payments With Transparency') &&
    str_contains($html, 'A Fair Process When Things Go Wrong')
);

// 5. How It Works (5 steps)
check("How CreatorTrust Works has all 5 numbered steps (01..05)",
    str_contains($html, 'Brands Create Campaigns') &&
    str_contains($html, 'Creators Apply') &&
    str_contains($html, 'Collaboration &amp; Content Submission') &&
    str_contains($html, 'Content Verification') &&
    str_contains($html, 'Escrow Release or Dispute Resolution')
);

// 6. Brand & Creator section
check("For Brands and For Creators sections present with CTAs",
    str_contains($html, 'Start a Campaign') &&
    str_contains($html, 'Explore Opportunities') &&
    str_contains($html, '/auth/register.php?role=brand') &&
    str_contains($html, '/auth/register.php?role=creator')
);

// 7. Final CTA
check("Final CTA has 'Make Every Collaboration Count.'",
    str_contains($html, 'Make Every Collaboration') && str_contains($html, 'Count.')
);

// 8. Footer
check("Footer has valid platform & account links",
    str_contains($html, '/auth/login.php') &&
    str_contains($html, '/auth/register.php') &&
    str_contains($html, '/docs/index.php')
);

// 9. Auth preservation & Navbar State checks (Guest vs Brand vs Creator vs Admin vs Logout)
preg_match('/<div class="ct-nav-actions">(.*?)<\/div>/s', $html, $guestNavM);
$guestNav = $guestNavM[1] ?? '';
check("Guest navbar shows Login link (/auth/login.php) and gold Get Started button (/auth/register.php)",
    str_contains($guestNav, '/auth/login.php') &&
    str_contains($guestNav, 'Login') &&
    str_contains($guestNav, '/auth/register.php') &&
    str_contains($guestNav, 'Get Started') &&
    str_contains($guestNav, 'ct-btn-gold') &&
    !str_contains($guestNav, 'Dashboard')
);

$brandCookie = curlLogin('techpulse@brand.io', 'password123');
$brandIndex = httpGet("{$baseUrl}/index.php", $brandCookie);
preg_match('/<div class="ct-nav-actions">(.*?)<\/div>/s', $brandIndex['body'], $brandNavM);
$brandNav = $brandNavM[1] ?? '';
check("Authenticated Brand navbar shows Dashboard (/dashboard.php) and Logout, hiding Login/Get Started",
    str_contains($brandNav, '/dashboard.php') &&
    str_contains($brandNav, '/auth/logout.php') &&
    !str_contains($brandNav, '/auth/login.php') &&
    !str_contains($brandNav, 'Get Started')
);
@unlink($brandCookie);

$creatorCookie = curlLogin('sarah_creates@creator.io', 'password123');
$creatorIndex = httpGet("{$baseUrl}/index.php", $creatorCookie);
preg_match('/<div class="ct-nav-actions">(.*?)<\/div>/s', $creatorIndex['body'], $creatorNavM);
$creatorNav = $creatorNavM[1] ?? '';
check("Authenticated Creator navbar shows Dashboard (/dashboard.php) and Logout",
    str_contains($creatorNav, '/dashboard.php') &&
    str_contains($creatorNav, '/auth/logout.php')
);

// Verify logout resets navbar back to Login & Get Started
httpGet("{$baseUrl}/auth/logout.php", $creatorCookie);
$afterLogout = httpGet("{$baseUrl}/index.php", $creatorCookie);
preg_match('/<div class="ct-nav-actions">(.*?)<\/div>/s', $afterLogout['body'], $afterNavM);
$afterNav = $afterNavM[1] ?? '';
check("After logout, navbar restores Login and Get Started",
    str_contains($afterNav, '/auth/login.php') && str_contains($afterNav, '/auth/register.php')
);
@unlink($creatorCookie);

$adminCookie = curlLogin('admin@creatortrust.io', 'password123');
$adminIndex = httpGet("{$baseUrl}/index.php", $adminCookie);
preg_match('/<div class="ct-nav-actions">(.*?)<\/div>/s', $adminIndex['body'], $adminNavM);
$adminNav = $adminNavM[1] ?? '';
check("Authenticated Admin navbar shows Dashboard (/admin.php) and Logout",
    str_contains($adminNav, '/admin.php') && str_contains($adminNav, '/auth/logout.php')
);
@unlink($adminCookie);

echo "=================================================================" . PHP_EOL;
echo "  SUMMARY: {$pass} PASSED, {$fail} FAILED" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

if ($fail > 0) {
    exit(1);
}
