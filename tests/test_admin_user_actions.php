<?php
/**
 * Integration & Security Test Suite for Admin Users & Roles Actions:
 * 1. Profile (live MySQL fetch for Creator & Brand, campaigns, moderation notes)
 * 2. Flag (confirmation/reason validation, DB status, audit log, reload persistence)
 * 3. Suspend & Unsuspend (DB status, login block, active session ejection on protected routes,
 *    preserved campaign/transaction records, self/admin protection, reactivation)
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

function httpLogin(string $email, string $password): array {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_usr_act_');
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
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $redir = curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '';
    curl_close($ch);

    return ['cookie' => $cookie, 'code' => $code, 'body' => $body, 'redir' => $redir];
}

function httpGet(string $url, string $cookie, bool $follow = false): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $redir = curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '';
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'redir' => $redir];
}

function httpPost(string $url, array $data, string $cookie): array {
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

echo "=================================================================" . PHP_EOL;
echo "  CREATORTRUST — ADMIN USER ACTIONS (PROFILE / FLAG / SUSPEND)" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

$adminAuth = httpLogin('admin@creatortrust.io', 'password123');
$adminCookie = $adminAuth['cookie'];
check("Admin login succeeded", $adminAuth['code'] === 302);

$usersHtmlRes = httpGet("{$baseUrl}/admin.php?tab=users&sub=all", $adminCookie);
$usersHtml = $usersHtmlRes['body'];
preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $usersHtml, $cm);
$csrf = $cm[1] ?? '';
check("Admin Users & Roles page loads with CSRF token", $usersHtmlRes['code'] === 200 && $csrf !== '');

// Identify real Brand, Creator, and Admin records from MySQL
$adminUser = Database::fetch("SELECT id, email, status FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
$brandUser = Database::fetch("SELECT id, name, email, role, platform, handle FROM users WHERE role = 'brand' ORDER BY id ASC LIMIT 1");
$creatorUser = Database::fetch("SELECT id, name, email, role, platform, handle FROM users WHERE role = 'creator' ORDER BY id ASC LIMIT 1");

check("Found real Admin, Brand, and Creator rows in MySQL", !empty($adminUser) && !empty($brandUser) && !empty($creatorUser));

$adminId = (int)$adminUser['id'];
$brandId = (int)$brandUser['id'];
$creatorId = (int)$creatorUser['id'];

$brandCampCountBefore = (int)(Database::fetch("SELECT COUNT(*) AS c FROM campaigns WHERE brand_id = ?", [$brandId])['c'] ?? 0);
$creatorCampCountBefore = (int)(Database::fetch("SELECT COUNT(*) AS c FROM campaigns WHERE selected_creator_id = ?", [$creatorId])['c'] ?? 0);
$txCountBefore = (int)(Database::fetch("SELECT COUNT(*) AS c FROM escrow_transactions")['c'] ?? 0);

// 1. PROFILE TESTS
check("Users table binds distinct admOpenUserProfile(id) calls for Brand & Creator",
    str_contains($usersHtml, "admOpenUserProfile({$brandId})") &&
    str_contains($usersHtml, "admOpenUserProfile({$creatorId})") &&
    str_contains($usersHtml, "is-open")
);

$cProfRes = httpGet("{$baseUrl}/admin.php?tab=users&user_profile_id={$creatorId}", $adminCookie);
$cProf = json_decode($cProfRes['body'], true);
$expectedCreatorCampTotal = (int)(Database::fetch("SELECT COUNT(*) AS c FROM campaigns WHERE brand_id = ? OR selected_creator_id = ?", [$creatorId, $creatorId])['c'] ?? 0);
check("Profile JSON for Creator #{$creatorId} matches real MySQL fields, rich previews, evidence & campaign totals",
    $cProfRes['code'] === 200 &&
    (int)($cProf['id'] ?? 0) === $creatorId &&
    ($cProf['email'] ?? '') === $creatorUser['email'] &&
    ($cProf['role'] ?? '') === 'CREATOR' &&
    !empty($cProf['avatar_url']) &&
    isset($cProf['registered_at'], $cProf['content_previews'], $cProf['verification_evidence'], $cProf['campaign_summary']['volume_label']) &&
    (int)($cProf['campaign_summary']['total'] ?? -1) === $expectedCreatorCampTotal
);

$bProfRes = httpGet("{$baseUrl}/admin.php?tab=users&user_profile_id={$brandId}", $adminCookie);
$bProf = json_decode($bProfRes['body'], true);
check("Profile JSON for Brand #{$brandId} matches real MySQL fields, brand expenditure label & portfolio",
    $bProfRes['code'] === 200 &&
    (int)($bProf['id'] ?? 0) === $brandId &&
    ($bProf['email'] ?? '') === $brandUser['email'] &&
    ($bProf['role'] ?? '') === 'BRAND' &&
    ($bProf['campaign_summary']['volume_label'] ?? '') === 'Total Expenditure' &&
    !empty($bProf['campaigns'])
);

$badProfRes = httpGet("{$baseUrl}/admin.php?tab=users&user_profile_id=999999", $adminCookie);
check("Profile JSON for non-existent user returns HTTP 404", $badProfRes['code'] === 404);

// 2. SECURITY: SELF & PROTECTED ADMIN ACCOUNT GUARDS
$selfSusp = httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $adminId,
    'new_status' => 'SUSPENDED',
    'admin_notes' => 'Should be blocked'
], $adminCookie);
$adminStatusAfter = Database::fetch("SELECT status FROM users WHERE id = ?", [$adminId])['status'] ?? '';
check("Admin cannot suspend own account (server-side block)",
    str_contains($selfSusp['body'], 'cannot suspend or modify') && $adminStatusAfter === 'ACTIVE'
);

// 3. FLAG TESTS (Creator + Brand)
$blankFlag = httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $creatorId,
    'new_status' => 'FLAGGED',
    'admin_notes' => ''
], $adminCookie);
check("Server rejects Flag action when reason is empty", str_contains($blankFlag['body'], 'Please enter a reason'));

$creatorFlagReason = "Unverified sponsorship disclosure on recent video";
$flagCreatorRes = httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $creatorId,
    'new_status' => 'FLAGGED',
    'admin_notes' => $creatorFlagReason
], $adminCookie);
$dbCreator = Database::fetch("SELECT status FROM users WHERE id = ?", [$creatorId]);
$flagAudit = Database::fetch("SELECT old_value, new_value FROM audit_logs WHERE entity_type = 'user' AND entity_id = ? AND action = 'USER_STATUS_UPDATED' ORDER BY id DESC LIMIT 1", [$creatorId]);
check("Creator #{$creatorId} flagged in MySQL with audit reason",
    ($dbCreator['status'] ?? '') === 'FLAGGED' &&
    str_contains($flagAudit['new_value'] ?? '', $creatorFlagReason)
);

$flaggedRefresh = httpGet("{$baseUrl}/admin.php?tab=users&status_filter=FLAGGED", $adminCookie);
$flaggedProf = json_decode(httpGet("{$baseUrl}/admin.php?tab=users&user_profile_id={$creatorId}", $adminCookie)['body'], true);
check("Flagged status persists after refresh and moderation reason appears in Profile details",
    str_contains($flaggedRefresh['body'], $creatorUser['email']) &&
    str_contains($flaggedRefresh['body'], 'FLAGGED') &&
    str_contains($flaggedProf['latest_moderation']['note'] ?? '', $creatorFlagReason)
);

$brandFlagReason = "Pending KYC review for high-budget campaign";
httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $brandId,
    'new_status' => 'FLAGGED',
    'admin_notes' => $brandFlagReason
], $adminCookie);
$dbBrandFlag = Database::fetch("SELECT status FROM users WHERE id = ?", [$brandId]);
check("Brand #{$brandId} flagged status persisted in MySQL", ($dbBrandFlag['status'] ?? '') === 'FLAGGED');

// 4. SUSPEND & LOGIN / SESSION ENFORCEMENT TESTS (Creator & Brand)
$creatorSession = httpLogin($creatorUser['email'], 'password123');
check("Active Creator can log in and view dashboard before suspension",
    $creatorSession['code'] === 302 &&
    httpGet("{$baseUrl}/dashboard.php", $creatorSession['cookie'])['code'] === 200
);

$suspCreatorRes = httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $creatorId,
    'new_status' => 'SUSPENDED',
    'admin_notes' => 'Account suspended during test audit'
], $adminCookie);
$dbCreatorSusp = Database::fetch("SELECT status FROM users WHERE id = ?", [$creatorId]);
check("Creator #{$creatorId} updated to SUSPENDED in MySQL", ($dbCreatorSusp['status'] ?? '') === 'SUSPENDED');

$suspLoginCreator = httpLogin($creatorUser['email'], 'password123');
check("Suspended Creator cannot log in (blocked on login.php)",
    $suspLoginCreator['code'] === 200 && str_contains($suspLoginCreator['body'], 'account has been suspended')
);

$ejectedDash = httpGet("{$baseUrl}/dashboard.php", $creatorSession['cookie']);
$ejectedEscrow = httpGet("{$baseUrl}/escrow.php", $creatorSession['cookie']);
check("Already-logged-in Creator session is rejected on protected pages once suspended",
    $ejectedDash['code'] === 302 &&
    str_contains($ejectedDash['redir'], 'account_suspended') &&
    $ejectedEscrow['code'] === 302
);

// Suspend Brand too & verify data preserved + login blocked
httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $brandId,
    'new_status' => 'SUSPENDED',
    'admin_notes' => 'Brand suspension test'
], $adminCookie);
$suspLoginBrand = httpLogin($brandUser['email'], 'password123');
check("Suspended Brand #{$brandId} cannot log in",
    $suspLoginBrand['code'] === 200 && str_contains($suspLoginBrand['body'], 'account has been suspended')
);

$brandCampAfter = (int)(Database::fetch("SELECT COUNT(*) AS c FROM campaigns WHERE brand_id = ?", [$brandId])['c'] ?? 0);
$creatorCampAfter = (int)(Database::fetch("SELECT COUNT(*) AS c FROM campaigns WHERE selected_creator_id = ?", [$creatorId])['c'] ?? 0);
$txAfter = (int)(Database::fetch("SELECT COUNT(*) AS c FROM escrow_transactions")['c'] ?? 0);
check("All existing campaigns and escrow transactions preserved after suspension",
    $brandCampAfter === $brandCampCountBefore &&
    $creatorCampAfter === $creatorCampCountBefore &&
    $txAfter === $txCountBefore
);

// Verify Unsuspend button visible for suspended accounts after refresh
$suspPage = httpGet("{$baseUrl}/admin.php?tab=users&status_filter=SUSPENDED", $adminCookie);
check("Suspended users appear with Unsuspend option after page refresh",
    str_contains($suspPage['body'], 'Unsuspend') && str_contains($suspPage['body'], $creatorUser['email'])
);

// 5. REACTIVATE / UNSUSPEND TESTS
httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $creatorId,
    'new_status' => 'ACTIVE',
    'admin_notes' => 'Creator restored'
], $adminCookie);
httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $brandId,
    'new_status' => 'ACTIVE',
    'admin_notes' => 'Brand restored'
], $adminCookie);

$reLoginCreator = httpLogin($creatorUser['email'], 'password123');
$reLoginBrand = httpLogin($brandUser['email'], 'password123');
$restoreAudit = Database::fetch("SELECT new_value FROM audit_logs WHERE entity_type = 'user' AND entity_id = ? AND action = 'USER_STATUS_UPDATED' ORDER BY id DESC LIMIT 1", [$creatorId]);

check("Reactivated Creator & Brand can log in again and access dashboard",
    $reLoginCreator['code'] === 302 &&
    $reLoginBrand['code'] === 302 &&
    httpGet("{$baseUrl}/dashboard.php", $reLoginCreator['cookie'])['code'] === 200 &&
    httpGet("{$baseUrl}/dashboard.php", $reLoginBrand['cookie'])['code'] === 200 &&
    str_contains($restoreAudit['new_value'] ?? '', 'Status: ACTIVE')
);

// 6. IN-PAGE MODAL & AJAX USER MODERATION TESTS (Zero alert/confirm/prompt in Users & Roles)
check("Users & Roles replaces browser popups with admOpenUserActionModal & in-page toasts",
    str_contains($usersHtml, 'admOpenUserActionModal') &&
    str_contains($usersHtml, 'admToastContainer') &&
    !str_contains($usersHtml, 'alert(') &&
    !str_contains($usersHtml, 'prompt(')
);

// Extract just the Users & Roles table body HTML to verify zero confirm() in Users & Roles buttons
$tableStart = strpos($usersHtml, '<table class="adm-table">');
$tableEnd = strpos($usersHtml, '</table>', $tableStart ?: 0);
$usersTableSlice = ($tableStart !== false && $tableEnd !== false) ? substr($usersHtml, $tableStart, $tableEnd - $tableStart) : '';
check("Users & Roles table buttons contain zero confirm()/alert()/prompt() dialogs",
    $usersTableSlice !== '' &&
    !str_contains($usersTableSlice, 'confirm(') &&
    !str_contains($usersTableSlice, 'alert(') &&
    !str_contains($usersTableSlice, 'prompt(')
);

// Test AJAX Flag empty reason -> 400 JSON validation error
$ch = curl_init("{$baseUrl}/admin.php?tab=users");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_COOKIEFILE, $adminCookie);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $creatorId,
    'new_status' => 'FLAGGED',
    'admin_notes' => '   ',
    'ajax' => '1'
]));
$ajaxEmptyBody = curl_exec($ch);
$ajaxEmptyCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$ajaxEmptyJson = json_decode($ajaxEmptyBody, true);
check("AJAX Flag with empty reason returns HTTP 400 validation error JSON",
    $ajaxEmptyCode === 400 &&
    ($ajaxEmptyJson['success'] ?? true) === false &&
    str_contains($ajaxEmptyJson['message'] ?? '', 'Please enter a reason')
);

// Test AJAX Flag with valid reason -> 200 JSON success + restore ACTIVE
$ajaxValid = httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $creatorId,
    'new_status' => 'FLAGGED',
    'admin_notes' => 'In-modal AJAX moderation test',
    'ajax' => '1'
], $adminCookie);
$ajaxValidJson = json_decode($ajaxValid['body'], true);
check("AJAX Flag with valid reason succeeds cleanly with JSON status FLAGGED",
    ($ajaxValidJson['success'] ?? false) === true &&
    ($ajaxValidJson['status'] ?? '') === 'FLAGGED'
);
httpPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf,
    'action' => 'update_user_status',
    'user_id' => $creatorId,
    'new_status' => 'ACTIVE',
    'admin_notes' => 'Restored after AJAX test',
    'ajax' => '1'
], $adminCookie);

// 7. CAMPAIGN GOVERNANCE VIEW BUTTON TESTS (3 distinct campaigns + 404 guard)
$campPageRes = httpGet("{$baseUrl}/admin.php?tab=campaigns", $adminCookie);
$campHtml = $campPageRes['body'];
check("Campaign Governance page loads with admOpenCampaignView handler",
    $campPageRes['code'] === 200 && str_contains($campHtml, 'admOpenCampaignView(')
);

$threeCampaigns = Database::query("SELECT id, title, brand_id, category, platform, budget, status FROM campaigns ORDER BY id DESC LIMIT 3");
check("Found at least 3 distinct campaigns in MySQL to test View modal", count($threeCampaigns) >= 3);

foreach ($threeCampaigns as $cRow) {
    $cid = (int)$cRow['id'];
    check("Campaign Governance table renders View button for Campaign #{$cid}",
        str_contains($campHtml, "admOpenCampaignView({$cid})")
    );
    $cvRes = httpGet("{$baseUrl}/admin.php?tab=campaigns&campaign_view_id={$cid}", $adminCookie);
    $cv = json_decode($cvRes['body'], true);
    check("Campaign View JSON #{$cid} returns exact MySQL details & status sections",
        $cvRes['code'] === 200 &&
        (int)($cv['id'] ?? 0) === $cid &&
        ($cv['title'] ?? '') === $cRow['title'] &&
        ($cv['status'] ?? '') === $cRow['status'] &&
        isset($cv['brand_name'], $cv['creator_name'], $cv['category'], $cv['platform'], $cv['description'], $cv['budget_formatted'], $cv['start_date'], $cv['deadline'], $cv['application_details'], $cv['deliverable_verification'], $cv['escrow_payment'])
    );
}

$seedCamp1 = Database::fetch("SELECT id, title, status FROM campaigns WHERE id = 1 LIMIT 1");
if ($seedCamp1) {
    $cv1 = json_decode(httpGet("{$baseUrl}/admin.php?tab=campaigns&campaign_view_id=1", $adminCookie)['body'], true);
    check("Campaign View JSON fetches distinct historical Campaign #1 cleanly",
        (int)($cv1['id'] ?? 0) === 1 && ($cv1['title'] ?? '') === $seedCamp1['title']
    );
}

$missingCampRes = httpGet("{$baseUrl}/admin.php?tab=campaigns&campaign_view_id=999999", $adminCookie);
check("Campaign View returns HTTP 404 JSON error for missing campaign ID", $missingCampRes['code'] === 404);

@unlink($adminCookie);
@unlink($creatorSession['cookie']);
@unlink($suspLoginCreator['cookie']);
@unlink($suspLoginBrand['cookie']);
@unlink($reLoginCreator['cookie']);
@unlink($reLoginBrand['cookie']);

echo "=================================================================" . PHP_EOL;
echo "  SUMMARY: {$pass} PASSED, {$fail} FAILED" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

if ($fail > 0) {
    exit(1);
}
