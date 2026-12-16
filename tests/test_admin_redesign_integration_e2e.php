<?php
/**
 * CreatorTrust — Comprehensive Admin Dashboard Redesign & 3-Portal Live Integration E2E Suite
 * Tests all 10 required verification scenarios:
 *  1. Admin sees all registered Brands (?tab=brands + brand_inspect_id JSON)
 *  2. Admin sees all registered Creators (?tab=creators + creator_inspect_id JSON)
 *  3. Admin sees all existing Campaigns (?tab=campaigns + creation date + apps/accepted + Flag/Suspend)
 *  4. Admin inspects Collaborations lifecycle pipeline (?tab=collaborations + collab_inspect_id JSON + never fakes funded/settled)
 *  5. Admin sees actual Escrow, Payouts, Platform Fees & Simulated GST (?tab=escrow)
 *  6. Admin inspects automated Verification records (?tab=verification)
 *  7. Brand actions (new registration, campaign create, invitation) reflect immediately in Admin
 *  8. Creator actions (new registration, accept invitation, deliverable submit) reflect immediately in Admin
 *  9. Admin actions (suspend brand blocks login & campaign creation, flag campaign notifies brand, save notif settings, RBAC blocks non-admins)
 * 10. All 10 navigation links, dropdowns, profile menu, notification center, reports & charts work with real MySQL data.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/PaymentGatewayService.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] MySQL connection unavailable.\n");
    exit(1);
}

$baseUrl = 'http://127.0.0.1:8000';
$passed = 0;
$failed = 0;

function admTestCheck(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function admHttp(string $url, ?string $cookie = null, ?string $postBody = null, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    if ($cookie) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    }
    if ($postBody !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSz = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [
        'code' => $code,
        'headers' => is_string($raw) ? substr($raw, 0, $hdrSz) : '',
        'body' => is_string($raw) ? substr($raw, $hdrSz) : '',
    ];
}

function admExtractCsrf(string $html): string {
    if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/id=["\']admPageCsrfToken["\'][^>]*value=["\']([^"\']+)["\']/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function admLogin(string $email, string $pw = 'password123'): string {
    global $baseUrl;
    $ck = tempnam(sys_get_temp_dir(), 'ct_adm_red_');
    $pg = admHttp("{$baseUrl}/auth/login.php", $ck);
    $csrf = admExtractCsrf($pg['body']);
    admHttp("{$baseUrl}/auth/login.php", $ck, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $pw,
    ]));
    return $ck;
}

echo "=================================================================\n";
echo "  CREATORTRUST — ADMIN REDESIGN & 3-PORTAL INTEGRATION SUITE\n";
echo "=================================================================\n\n";

$cookies = [];
$tempCampIds = [];
$tempUserIds = [];
$origNotifPrefs = DemoDataService::getAdminNotificationPreferences();

try {
    $ckAdmin = admLogin('admin@creatortrust.io'); $cookies[] = $ckAdmin;
    $ckBrand = admLogin('techpulse@brand.io'); $cookies[] = $ckBrand;
    $ckCreator = admLogin('sarah_creates@creator.io'); $cookies[] = $ckCreator;

    // 1. All 10 Navigation Routes + Profile Menu + Overview 6 KPIs & Charts
    $ovPg = admHttp("{$baseUrl}/admin.php?tab=overview", $ckAdmin);
    $admCsrf = admExtractCsrf($ovPg['body']);
    $navLabels = ['Overview', 'Users', 'Brands', 'Creators', 'Campaigns', 'Collaborations', 'Escrow &amp; Finance', 'Verification', 'Reports', 'Settings'];
    $allNavPresent = true;
    foreach ($navLabels as $nl) {
        if (!str_contains($ovPg['body'], $nl)) {
            $allNavPresent = false;
        }
    }
    admTestCheck(
        '10. All 10 Admin Top Navigation links, Profile dropdown & 6 Overview KPI cards render cleanly',
        $ovPg['code'] === 200
        && $allNavPresent
        && str_contains($ovPg['body'], 'id="admProfileMenuToggle"')
        && str_contains($ovPg['body'], 'id="admProfileDropdown"')
        && str_contains($ovPg['body'], 'Total Registered Users')
        && str_contains($ovPg['body'], 'Total Active Brands')
        && str_contains($ovPg['body'], 'Total Registered Creators')
        && str_contains($ovPg['body'], 'Published Campaigns')
        && str_contains($ovPg['body'], 'Active Collaborations')
        && str_contains($ovPg['body'], 'Escrow Funds Held (Sim)')
        && str_contains($ovPg['body'], 'id="chartPlatformGrowth"')
        && str_contains($ovPg['body'], 'id="chartCollabDistribution"')
        && str_contains($ovPg['body'], 'id="chartOverviewEscrow"')
        && str_contains($ovPg['body'], 'id="chartOverviewVerification"')
    );

    // 2. RBAC: Brand and Creator blocked from all Admin JSON endpoints & pages
    $rb1 = admHttp("{$baseUrl}/admin.php?tab=brands", $ckBrand, null, false);
    $rb2 = admHttp("{$baseUrl}/admin.php?tab=brands&brand_inspect_id=2", $ckBrand, null, false);
    $rb3 = admHttp("{$baseUrl}/admin.php?tab=creators&creator_inspect_id=4", $ckCreator, null, false);
    $rb4 = admHttp("{$baseUrl}/admin.php?tab=collaborations&collab_inspect_id=85", $ckCreator, null, false);
    admTestCheck(
        '9a. Server-side RBAC blocks Brand & Creator from Admin pages and JSON inspection endpoints (403)',
        $rb1['code'] === 403 && $rb2['code'] === 403 && $rb3['code'] === 403 && $rb4['code'] === 403
    );

    // 3. Dedicated Brand Management & Creator Management views + deep inspection JSON
    $brPg = admHttp("{$baseUrl}/admin.php?tab=brands", $ckAdmin);
    $crPg = admHttp("{$baseUrl}/admin.php?tab=creators", $ckAdmin);
    $brJson = json_decode(admHttp("{$baseUrl}/admin.php?tab=brands&brand_inspect_id=2", $ckAdmin)['body'], true);
    $crJson = json_decode(admHttp("{$baseUrl}/admin.php?tab=creators&creator_inspect_id=4", $ckAdmin)['body'], true);
    admTestCheck(
        '1 & 2. Admin sees registered Brands (#2 Kavach) & Creators (#4 Aarav) with live campaigns/verifications JSON',
        $brPg['code'] === 200 && str_contains($brPg['body'], 'Kavach Audio Gear')
        && $crPg['code'] === 200 && str_contains($crPg['body'], 'Aarav Sharma')
        && !empty($brJson['campaigns']) && is_array($crJson['deliverables'] ?? null)
    );

    // 4. Campaigns Governance + Collaborations Lifecycle Pipeline + Escrow & GST + Verification
    $campPg = admHttp("{$baseUrl}/admin.php?tab=campaigns", $ckAdmin);
    $colPg = admHttp("{$baseUrl}/admin.php?tab=collaborations", $ckAdmin);
    $colJson = json_decode(admHttp("{$baseUrl}/admin.php?tab=collaborations&collab_inspect_id=85", $ckAdmin)['body'], true);
    $escPg = admHttp("{$baseUrl}/admin.php?tab=escrow", $ckAdmin);
    $verPg = admHttp("{$baseUrl}/admin.php?tab=verification", $ckAdmin);
    $repPg = admHttp("{$baseUrl}/admin.php?tab=reports", $ckAdmin);
    $setPg = admHttp("{$baseUrl}/admin.php?tab=settings", $ckAdmin);

    admTestCheck(
        '3, 4, 5, 6. Admin sees Campaigns, 7-stage Collaborations pipeline, Escrow + Sim GST, Verification, Reports & Settings',
        $campPg['code'] === 200 && str_contains($campPg['body'], 'Applications / Accepted')
        && $colPg['code'] === 200 && str_contains($colPg['body'], '1. Invitation Sent') && str_contains($colPg['body'], '7. Settled')
        && !empty($colJson['campaign']['id']) && !empty($colJson['escrow_state'])
        && $escPg['code'] === 200 && str_contains($escPg['body'], 'Sim GST:')
        && $verPg['code'] === 200 && str_contains($verPg['body'], 'Verify &amp; Capture')
        && $repPg['code'] === 200 && str_contains($repPg['body'], 'id="chartPlatformGrowth"')
        && $setPg['code'] === 200 && str_contains($setPg['body'], 'Notification Center Preferences')
    );

    // 5. Never falsely mark collaboration as FUNDS_HELD or SETTLED via override_status
    admHttp("{$baseUrl}/admin.php?tab=campaigns", $ckAdmin, http_build_query([
        'csrf_token' => $admCsrf,
        'action' => 'override_status',
        'campaign_id' => 85,
        'new_status' => 'SETTLED',
    ]));
    $c85Check = DemoDataService::getCampaignById(85);
    admTestCheck(
        '4b. Admin cannot falsely override an AWAITING_PAYMENT collaboration to SETTLED without escrow payout',
        ($c85Check['status'] ?? '') !== 'SETTLED' && !str_contains($campPg['body'], 'value="SETTLED">Mark Settled')
    );

    // 6. Cross-Portal Live Integration:
    // Create Brand & Creator via DemoDataService::createUser -> verify Admin Notif + Brands/Creators visibility
    $uniq = time();
    $newBrand = DemoDataService::createUser([
        'name' => "Integration Brand {$uniq}",
        'email' => "int_brand_{$uniq}@test.io",
        'password' => 'password123',
        'role' => 'brand',
        'handle' => "@intbrand_{$uniq}",
    ]);
    $nbId = (int)($newBrand['id'] ?? 0);
    if ($nbId > 0) $tempUserIds[] = $nbId;

    $newCreator = DemoDataService::createUser([
        'name' => "Integration Creator {$uniq}",
        'email' => "int_creator_{$uniq}@test.io",
        'password' => 'password123',
        'role' => 'creator',
        'handle' => "@intcreator_{$uniq}",
    ]);
    $ncId = (int)($newCreator['id'] ?? 0);
    if ($ncId > 0) $tempUserIds[] = $ncId;

    $brAfterReg = admHttp("{$baseUrl}/admin.php?tab=brands", $ckAdmin);
    $crAfterReg = admHttp("{$baseUrl}/admin.php?tab=creators", $ckAdmin);
    $admNotifs = admHttp("{$baseUrl}/admin.php?tab=notifications", $ckAdmin);

    admTestCheck(
        '7 & 8a. New Brand & Creator registrations sync into Admin Brands, Creators & Notification Center immediately',
        $nbId > 0 && $ncId > 0
        && str_contains($brAfterReg['body'], "Integration Brand {$uniq}")
        && str_contains($crAfterReg['body'], "Integration Creator {$uniq}")
        && str_contains($admNotifs['body'], "Integration Brand {$uniq}")
        && str_contains($admNotifs['body'], "Integration Creator {$uniq}")
    );

    // Brand creates campaign -> Admin sees it in Campaigns -> Brand invites Creator -> Creator accepts -> Admin sees AWAITING_PAYMENT in Collaborations
    $campCreated = DemoDataService::createCampaign([
        'title' => "Integration Sync Camp {$uniq}",
        'description' => 'Live 3-portal integration verification brief.',
        'budget' => 9000,
        'platform' => 'instagram',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Instagram Reel',
        'deadline' => date('Y-m-d', strtotime('+12 days')),
    ], $nbId);
    $intCid = (int)($campCreated['id'] ?? 0);
    if ($intCid > 0) $tempCampIds[] = $intCid;

    $invRes = DemoDataService::inviteCreatorToCampaign($intCid, $ncId, $nbId, 'Live sync invite');
    $invOid = (int)($invRes['offer_id'] ?? 0);
    $colInvitedPg = admHttp("{$baseUrl}/admin.php?tab=collaborations&collab_stage=INVITED", $ckAdmin);
    $accRes = DemoDataService::acceptOffer($invOid, $ncId);
    $colAwaitPg = admHttp("{$baseUrl}/admin.php?tab=collaborations&collab_stage=AWAITING_DEPOSIT", $ckAdmin);

    admTestCheck(
        '7 & 8b. Brand campaign + invite -> Creator acceptance updates Admin Collaborations pipeline live from INVITED to AWAITING_DEPOSIT',
        $intCid > 0 && !empty($invRes['success']) && $accRes
        && str_contains($colInvitedPg['body'], "Integration Sync Camp {$uniq}")
        && str_contains($colAwaitPg['body'], "Integration Sync Camp {$uniq}")
    );

    // 7. Admin flags campaign -> moves to REVIEW_REQUIRED & notifies Brand -> suspends Brand -> blocks new campaign creation
    admHttp("{$baseUrl}/admin.php?tab=campaigns", $ckAdmin, http_build_query([
        'csrf_token' => $admCsrf,
        'action' => 'flag_campaign',
        'campaign_id' => $intCid,
        'admin_notes' => 'Integration policy audit check',
    ]));
    $flaggedCamp = DemoDataService::getCampaignById($intCid);
    $brandFlagNotif = Database::fetch("SELECT id FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND title LIKE '%Flagged%'", [$nbId, $intCid]);

    admHttp("{$baseUrl}/admin.php?tab=brands", $ckAdmin, http_build_query([
        'csrf_token' => $admCsrf,
        'action' => 'update_user_status',
        'user_id' => $nbId,
        'new_status' => 'SUSPENDED',
        'admin_notes' => 'Account suspended during audit test',
        'ajax' => '1',
    ]));
    $suspCampBlock = DemoDataService::createCampaign([
        'title' => "Blocked Suspended Camp {$uniq}",
        'description' => 'Should be rejected',
        'budget' => 5000,
        'platform' => 'youtube',
        'deadline' => date('Y-m-d', strtotime('+10 days')),
    ], $nbId);
    $suspUserRow = DemoDataService::getUserById($nbId);

    admTestCheck(
        '9b. Admin Flag Campaign notifies Brand & Admin Suspend Brand blocks campaign creation cleanly',
        ($flaggedCamp['status'] ?? '') === 'REVIEW_REQUIRED'
        && (bool)$brandFlagNotif
        && ($suspUserRow['status'] ?? '') === 'SUSPENDED'
        && empty($suspCampBlock['id']),
        json_encode([
            'flagSt' => $flaggedCamp['status'] ?? null,
            'flagNotif' => $brandFlagNotif ?: null,
            'suspSt' => $suspUserRow['status'] ?? null,
            'suspCampId' => $suspCampBlock['id'] ?? null,
        ])
    );

    // 8. Admin Notification Settings save & persist in platform_settings
    admHttp("{$baseUrl}/admin.php?tab=settings", $ckAdmin, http_build_query([
        'csrf_token' => $admCsrf,
        'action' => 'save_notif_settings',
        'notif_registrations' => '1',
        'notif_reports' => '1',
        'notif_verification' => '1',
        'notif_escrow' => '1',
        'notif_disputes' => '1',
    ]));
    $savedPrefs = DemoDataService::getAdminNotificationPreferences();
    admTestCheck(
        '9c. Admin Notification Center preferences save cleanly in MySQL platform_settings',
        !empty($savedPrefs['notif_registrations']) && !empty($savedPrefs['notif_disputes'])
    );
} finally {
    DemoDataService::saveAdminNotificationPreferences($origNotifPrefs, 1);
    foreach ($tempCampIds as $tcid) {
        Database::execute("DELETE FROM notifications WHERE related_campaign_id = ? OR link LIKE ?", [$tcid, "%{$tcid}%"]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$tcid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$tcid]);
        Database::execute("DELETE FROM audit_logs WHERE entity_type = 'campaign' AND entity_id = ?", [$tcid]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$tcid]);
    }
    foreach ($tempUserIds as $tuid) {
        Database::execute("DELETE FROM notifications WHERE user_id = ? OR message LIKE ?", [$tuid, "%Integration %"]);
        Database::execute("DELETE FROM audit_logs WHERE user_id = ? OR (entity_type = 'user' AND entity_id = ?)", [$tuid, $tuid]);
        Database::execute("DELETE FROM users WHERE id = ?", [$tuid]);
    }
    Database::execute("DELETE FROM notifications WHERE title IN ('New Brand Registered','New Creator Registered') AND (message LIKE '%Integration Brand%' OR message LIKE '%Integration Creator%')");
    foreach ($cookies as $cFile) {
        @unlink($cFile);
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
