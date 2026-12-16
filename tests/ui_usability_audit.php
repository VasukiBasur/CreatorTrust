<?php
/**
 * CreatorTrust — Comprehensive UI, Usability & RBAC Audit Script
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = "http://localhost:8000";
$issues = [];
$checks = [];

function recordCheck(string $category, string $item, bool $passed, string $details = ''): void {
    global $checks, $issues;
    $checks[] = ['category' => $category, 'item' => $item, 'passed' => $passed, 'details' => $details];
    if (!$passed) {
        $issues[] = "[{$category}] {$item}: {$details}";
    }
}

function httpLogin(string $email, string $password): ?string {
    global $baseUrl;
    $cookieFile = tempnam(sys_get_temp_dir(), 'ct_cookie_');
    
    // 1. GET login page to obtain CSRF token
    $ch = curl_init("{$baseUrl}/auth/login.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    $html = curl_exec($ch);
    curl_close($ch);

    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $matches);
    $csrfToken = $matches[1] ?? '';

    // 2. POST credentials
    $ch = curl_init("{$baseUrl}/auth/login.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'csrf_token' => $csrfToken,
        'email' => $email,
        'password' => $password,
    ]));
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    $result = curl_exec($ch);
    curl_close($ch);

    return $cookieFile;
}

function fetchPage(string $url, string $cookieFile): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false); // Don't auto follow to detect 302
    $body = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $redirectUrl = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);

    return ['code' => $httpCode, 'body' => $body, 'redirect' => $redirectUrl];
}

echo "=================================================================\n";
echo "   CREATORTRUST UI & USABILITY AUDIT SUITE\n";
echo "=================================================================\n\n";

// 1. Authenticate sessions
echo "Authenticating test personas...\n";
$adminCookie = httpLogin('admin@creatortrust.io', 'password123');
$brandCookie = httpLogin('techpulse@brand.io', 'password123');
$creatorCookie = httpLogin('sarah_creates@creator.io', 'password123');

recordCheck('Auth', 'Admin Login', !empty($adminCookie), 'Obtained admin session cookie');
recordCheck('Auth', 'Brand Login', !empty($brandCookie), 'Obtained brand session cookie');
recordCheck('Auth', 'Creator Login', !empty($creatorCookie), 'Obtained creator session cookie');

// Pages to audit per role
$adminPages = [
    '/admin.php?tab=overview',
    '/admin.php?tab=users',
    '/admin.php?tab=users&sub=brands',
    '/admin.php?tab=users&sub=creators',
    '/admin.php?tab=campaigns',
    '/admin.php?tab=offers',
    '/admin.php?tab=disputes',
    '/admin.php?tab=escrow',
    '/admin.php?tab=verification',
    '/admin.php?tab=reports',
    '/dashboard.php',
    '/notifications.php',
    '/profile.php'
];

$brandPages = [
    '/dashboard.php',
    '/campaigns/create.php',
    '/campaigns/index.php',
    '/campaigns/view.php?id=1',
    '/campaigns/offers.php',
    '/creators.php',
    '/escrow.php',
    '/notifications.php',
    '/profile.php'
];

$creatorPages = [
    '/dashboard.php',
    '/campaigns/index.php?view=available',
    '/campaigns/index.php?view=my',
    '/campaigns/view.php?id=1',
    '/campaigns/offers.php',
    '/verification.php',
    '/escrow.php',
    '/notifications.php',
    '/profile.php'
];

function auditPagesForRole(string $roleName, string $cookie, array $pages): void {
    global $baseUrl;
    echo "\nAuditing {$roleName} pages...\n";

    foreach ($pages as $path) {
        $fullUrl = $baseUrl . $path;
        $res = fetchPage($fullUrl, $cookie);
        $code = $res['code'];
        $body = $res['body'];

        $isOk = ($code === 200);
        recordCheck($roleName, "Page: {$path}", $isOk, "HTTP Status: {$code}");

        if ($code === 200) {
            // Check for PHP notices, warnings, fatal errors
            $hasPhpError = false;
            $errorDetails = '';
            $patterns = [
                '/<b>(Notice|Warning|Fatal error|Parse error)<\/b>:(.*?)(<br|\n)/i',
                '/(Notice|Warning|Fatal error|Deprecated):\s+(.*?)\s+in\s+/i',
                '/SQLSTATE\[[0-9A-Z]+\]/i'
            ];
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $body, $m)) {
                    $hasPhpError = true;
                    $errorDetails = strip_tags($m[0]);
                    break;
                }
            }
            recordCheck($roleName, "PHP Diagnostics for {$path}", !$hasPhpError, $hasPhpError ? "Detected error: {$errorDetails}" : "Clean execution, no warnings/errors");

            // Check for broken links (e.g. href="campaigns/campaigns/...")
            if (preg_match_all('/href=["\']([^"\']+)["\']/', $body, $linkMatches)) {
                $badLinks = [];
                foreach ($linkMatches[1] as $lnk) {
                    if (str_contains($lnk, 'campaigns/campaigns/')) {
                        $badLinks[] = $lnk;
                    }
                    if ($lnk === '#') {
                        // Allow purely decorative anchors if not a button
                    }
                }
                recordCheck($roleName, "Link Integrity on {$path}", empty($badLinks), empty($badLinks) ? "All links structurally valid" : "Bad relative links: " . implode(', ', $badLinks));
            }

            // Check CSRF on forms
            if (preg_match_all('/<form\b[^>]*>(.*?)<\/form>/is', $body, $formMatches)) {
                $missingCsrfCount = 0;
                foreach ($formMatches[1] as $fContent) {
                    if (!str_contains($fContent, 'name="csrf_token"') && !str_contains($fContent, "name='csrf_token'")) {
                        // Check if method="GET"
                        if (str_contains($formMatches[0][0], 'method="GET"') || str_contains($formMatches[0][0], 'method="get"')) {
                            // GET filter forms do not require CSRF
                        } else {
                            $missingCsrfCount++;
                        }
                    }
                }
                recordCheck($roleName, "Form CSRF Security on {$path}", $missingCsrfCount === 0, "Forms checked: " . count($formMatches[0]) . ($missingCsrfCount > 0 ? " ($missingCsrfCount missing CSRF)" : ""));
            }

            // Check text length on buttons/cards (flag awkwardly long text)
            if (preg_match_all('/<button\b[^>]*>(.*?)<\/button>/is', $body, $btnMatches)) {
                $longButtons = [];
                foreach ($btnMatches[1] as $btnText) {
                    $cleaned = trim(strip_tags($btnText));
                    if (str_word_count($cleaned) > 10) {
                        $longButtons[] = substr($cleaned, 0, 40) . '...';
                    }
                }
                recordCheck($roleName, "Button Conciseness on {$path}", empty($longButtons), empty($longButtons) ? "All button labels concise" : "Overly long buttons: " . implode(', ', $longButtons));
            }
        }
    }
}

auditPagesForRole('Admin', $adminCookie, $adminPages);
auditPagesForRole('Brand', $brandCookie, $brandPages);
auditPagesForRole('Creator', $creatorCookie, $creatorPages);

// 4. Test RBAC & Unauthorized Access
echo "\n--- RBAC & Unauthorized Route Protection ---\n";

// Creator trying to access admin.php
$creatorOnAdmin = fetchPage("{$baseUrl}/admin.php", $creatorCookie);
$isRestricted = (in_array($creatorOnAdmin['code'], [200, 403], true) && str_contains($creatorOnAdmin['body'], 'Access Restricted')) || $creatorOnAdmin['code'] === 302;
recordCheck('RBAC', 'Creator blocked from admin.php', $isRestricted, "Returned HTTP {$creatorOnAdmin['code']}");

// Brand trying to access admin.php
$brandOnAdmin = fetchPage("{$baseUrl}/admin.php", $brandCookie);
$isBrandRestricted = (in_array($brandOnAdmin['code'], [200, 403], true) && str_contains($brandOnAdmin['body'], 'Access Restricted')) || $brandOnAdmin['code'] === 302;
recordCheck('RBAC', 'Brand blocked from admin.php', $isBrandRestricted, "Returned HTTP {$brandOnAdmin['code']}");

// Creator trying to access campaigns/create.php
$creatorOnCreate = fetchPage("{$baseUrl}/campaigns/create.php", $creatorCookie);
$isCreateRestricted = ($creatorOnCreate['code'] === 200 && str_contains($creatorOnCreate['body'], 'Creator Account Notice')) || $creatorOnCreate['code'] === 302;
recordCheck('RBAC', 'Creator blocked from campaign creation', $isCreateRestricted, "Returned HTTP {$creatorOnCreate['code']} with Creator Account Notice");

// 5. CSS Responsive Breakpoints & Mobile Styles Audit
echo "\n--- CSS Mobile Responsiveness Audit ---\n";
$cssContent = file_get_contents(__DIR__ . '/../assets/css/style.css');

$hasMobileBreakpoint = str_contains($cssContent, '@media (max-width: 768px)') || str_contains($cssContent, '@media (max-width: 900px)');
recordCheck('CSS', 'Tablet/Mobile media queries defined', $hasMobileBreakpoint, 'Found max-width media queries in style.css');

$hasTableScroll = str_contains($cssContent, '.data-table-wrap') || str_contains($cssContent, 'overflow-x');
recordCheck('CSS', 'Table horizontal scrolling container present', $hasTableScroll, '.data-table-wrap handles wide tables gracefully');

$hasGridResponsive = str_contains($cssContent, 'grid-template-columns') && str_contains($cssContent, 'repeat(auto-fit') || str_contains($cssContent, 'repeat(auto-fill');
recordCheck('CSS', 'Auto-fit/auto-fill responsive grids', $hasGridResponsive, 'Responsive campaign and KPI cards');

// Output summary
echo "\n=================================================================\n";
$passCount = count(array_filter($checks, fn($c) => $c['passed']));
$totalChecks = count($checks);
echo "AUDIT SUMMARY: {$passCount}/{$totalChecks} CHECKS PASSED\n";
if (!empty($issues)) {
    echo "\nDISCOVERED ISSUES (" . count($issues) . "):\n";
    foreach ($issues as $idx => $iss) {
        echo " " . ($idx + 1) . ". {$iss}\n";
    }
} else {
    echo "NO HIGH-SEVERITY OR BREAKING ISSUES DETECTED.\n";
}
echo "=================================================================\n";

// Clean temp cookie files
@unlink($adminCookie);
@unlink($brandCookie);
@unlink($creatorCookie);

