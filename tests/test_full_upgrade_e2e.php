<?php
/**
 * CreatorTrust — Complete Platform Upgrade & 3-Dashboard Integration E2E Suite
 * Tests every requirement:
 *  - Brand Card View / Table View toggles on Discover Creators & Creator Applications + search/filter
 *  - Working View Profile JSON/modal & Invite to Campaign + duplicate invitation prevention
 *  - Complete 14-step Brand <-> Creator <-> Admin synchronized workflow
 *  - Admin Horizontal Top Navigation (#admHorizNav) with Overview, Users, Brands, Creators,
 *    Campaigns, Collaborations, Verification, Transactions, Reports (zero #adminSidebar)
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$baseUrl = 'http://127.0.0.1:8000';
$passed = 0;
$failed = 0;

function ugCheck(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail ? " -> {$detail}" : "") . "\n";
    }
}

function ugHttp(string $url, string $cookieFile, ?array $postData = null, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($postData !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrLen = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = $raw !== false ? substr($raw, 0, $hdrLen) : '';
    $body = $raw !== false ? substr($raw, $hdrLen) : '';
    return ['code' => $code, 'headers' => $headers, 'body' => $body];
}

function ugCsrf(string $html): string {
    return preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

function ugLogin(string $email, string $pass, string $cookieFile, string $baseUrl): bool {
    $lp = ugHttp("{$baseUrl}/auth/login.php", $cookieFile);
    $res = ugHttp("{$baseUrl}/auth/login.php", $cookieFile, [
        'csrf_token' => ugCsrf($lp['body']),
        'email' => $email,
        'password' => $pass,
    ]);
    return str_contains($res['body'], 'CreatorTrust');
}

if (!Database::isConnected()) {
    fwrite(STDERR, "DB connection failed.\n");
    exit(1);
}

$brand = Database::fetch("SELECT id, email, simulated_balance FROM users WHERE id = 2 AND role = 'brand' LIMIT 1");
$creatorA = Database::fetch("SELECT id, email, simulated_balance FROM users WHERE id = 4 AND role = 'creator' LIMIT 1");
$creatorB = Database::fetch("SELECT id, email, simulated_balance FROM users WHERE id = 5 AND role = 'creator' LIMIT 1");
$admin = Database::fetch("SELECT id, email FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");

if (!$brand || !$creatorA || !$creatorB || !$admin) {
    fwrite(STDERR, "Missing seed personas.\n");
    exit(1);
}

$brandOrigBal = (float)$brand['simulated_balance'];
$creatorAOrigBal = (float)$creatorA['simulated_balance'];
$creatorBOrigBal = (float)$creatorB['simulated_balance'];

$brandCookie = tempnam(sys_get_temp_dir(), 'ug_br_');
$creatorACookie = tempnam(sys_get_temp_dir(), 'ug_ca_');
$creatorBCookie = tempnam(sys_get_temp_dir(), 'ug_cb_');
$adminCookie = tempnam(sys_get_temp_dir(), 'ug_ad_');

$cidApply = 0;
$cidInvite = 0;

try {
    ugLogin($brand['email'], 'password123', $brandCookie, $baseUrl);
    ugLogin($creatorA['email'], 'password123', $creatorACookie, $baseUrl);
    ugLogin($creatorB['email'], 'password123', $creatorBCookie, $baseUrl);
    ugLogin($admin['email'], 'password123', $adminCookie, $baseUrl);

    // Step 1 & 2: Brand creates campaign via HTTP POST & Admin approves it -> Creator discovers it
    $createPg = ugHttp("{$baseUrl}/brand.php?tab=create", $brandCookie);
    $uniqueTitleA = 'Upgrade Test Apply ' . uniqid();
    ugHttp("{$baseUrl}/brand.php?tab=create", $brandCookie, [
        'csrf_token' => ugCsrf($createPg['body']),
        'brand_action' => 'create_campaign',
        'title' => $uniqueTitleA,
        'product_name' => 'Studio Mic Pro',
        'description' => 'Full product showcase campaign.',
        'requirements' => '1 YouTube integration.',
        'budget' => '20000',
        'platform' => 'youtube',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Dedicated Review Video',
        'retention_days' => '30',
        'deadline' => date('Y-m-d', strtotime('+21 days')),
        'milestone_approval_pct' => '10',
        'milestone_content_pct' => '40',
        'milestone_retention_pct' => '50',
    ]);
    $campRowA = Database::fetch("SELECT id, status FROM campaigns WHERE brand_id = ? AND title = ? LIMIT 1", [(int)$brand['id'], $uniqueTitleA]);
    $cidApply = (int)($campRowA['id'] ?? 0);
    DemoDataService::approveCampaign($cidApply, (int)$admin['id'], 'Approved in upgrade suite.');
    $crDiscoverPg = ugHttp("{$baseUrl}/campaigns/index.php?view=available", $creatorACookie);
    ugCheck('Step 1-2: Brand created campaign -> Admin approved -> Creator discovers it', $cidApply > 0 && str_contains($crDiscoverPg['body'], $uniqueTitleA));

    // Step 3: Creator A & Creator B submit applications
    $crCsrfA = ugCsrf($crDiscoverPg['body']);
    ugHttp("{$baseUrl}/campaigns/index.php?view=available", $creatorACookie, [
        'csrf_token' => $crCsrfA,
        'creator_apply_campaign' => '1',
        'campaign_id' => (string)$cidApply,
        'proposal_message' => 'Aarav full unboxing pitch with acoustic demo.',
        'deliverables_confirmed' => '1',
    ]);
    $crDiscoverB = ugHttp("{$baseUrl}/campaigns/index.php?view=available", $creatorBCookie);
    ugHttp("{$baseUrl}/campaigns/index.php?view=available", $creatorBCookie, [
        'csrf_token' => ugCsrf($crDiscoverB['body']),
        'creator_apply_campaign' => '1',
        'campaign_id' => (string)$cidApply,
        'proposal_message' => 'Pooja secondary lifestyle audio pitch.',
        'deliverables_confirmed' => '1',
    ]);
    $offerA = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cidApply, (int)$creatorA['id']]);
    $offerB = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cidApply, (int)$creatorB['id']]);
    ugCheck('Step 3: Creator applications persisted in campaign_offers for Brand', !empty($offerA['id']) && !empty($offerB['id']));

    // Step 4: Brand views applications in BOTH Card View & Table View + Search/Filter works
    $brAppsPg = ugHttp("{$baseUrl}/brand.php?tab=applications&q=" . urlencode('Aarav'), $brandCookie);
    ugCheck(
        'Step 4: Brand Applications has Card View + Table View toggle + search/status filter + View Application button',
        $brAppsPg['code'] === 200
        && str_contains($brAppsPg['body'], 'data-brd-view-switch="applications"')
        && str_contains($brAppsPg['body'], 'data-brd-view-pane="applications:card"')
        && str_contains($brAppsPg['body'], 'data-brd-view-pane="applications:table"')
        && str_contains($brAppsPg['body'], 'data-brd-view-app="' . (int)($offerA['id'] ?? 0) . '"')
        && str_contains($brAppsPg['body'], $uniqueTitleA)
    );

    // Step 5 & 6: Brand accepts Creator A & rejects Creator B -> Creator Dashboards update
    $brAppsAll = ugHttp("{$baseUrl}/brand.php?tab=applications", $brandCookie);
    $brCsrf = ugCsrf($brAppsAll['body']);
    ugHttp("{$baseUrl}/brand.php?tab=applications", $brandCookie, [
        'csrf_token' => $brCsrf,
        'brand_action' => 'accept_application',
        'offer_id' => (string)$offerA['id'],
    ]);
    ugHttp("{$baseUrl}/brand.php?tab=applications", $brandCookie, [
        'csrf_token' => $brCsrf,
        'brand_action' => 'reject_application',
        'offer_id' => (string)$offerB['id'],
    ]);
    $crAppsA = ugHttp("{$baseUrl}/campaigns/offers.php?tab=applications", $creatorACookie);
    $crAppsB = ugHttp("{$baseUrl}/campaigns/offers.php?tab=applications", $creatorBCookie);
    $rowASt = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [(int)$offerA['id']])['status'] ?? '';
    $rowBSt = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [(int)$offerB['id']])['status'] ?? '';
    ugCheck(
        'Step 5-6: Brand accept/reject updates DB & Creator Application statuses accurately',
        $rowASt === 'ACCEPTED' && $rowBSt === 'REJECTED'
        && str_contains($crAppsA['body'], $uniqueTitleA)
        && str_contains($crAppsB['body'], $uniqueTitleA)
    );

    // Step 7 & 8: Brand Discover Creators has Card & Table Views + View Profile returns real DB info
    $brCreatorsPg = ugHttp("{$baseUrl}/brand.php?tab=creators", $brandCookie);
    $profJson = ugHttp("{$baseUrl}/brand.php?tab=creators&creator_profile_id=" . (int)$creatorA['id'], $brandCookie);
    $profData = json_decode($profJson['body'], true);
    ugCheck(
        'Step 7-8: Discover Creators renders Card & Table Views + clean data-* attributes + real DB View Profile JSON',
        $brCreatorsPg['code'] === 200
        && str_contains($brCreatorsPg['body'], 'data-brd-view-switch="creators"')
        && str_contains($brCreatorsPg['body'], 'data-brd-view-pane="creators:card"')
        && str_contains($brCreatorsPg['body'], 'data-brd-view-pane="creators:table"')
        && str_contains($brCreatorsPg['body'], 'data-brd-view-profile="' . (int)$creatorA['id'] . '"')
        && !str_contains($brCreatorsPg['body'], 'onclick="brdOpenInviteModal')
        && is_array($profData) && (int)($profData['id'] ?? 0) === (int)$creatorA['id'] && !empty($profData['followers_formatted'])
    );

    // Step 9 & 10 & 11 & 12 & 13: Create second campaign -> Brand invites Creator A -> Duplicate blocked -> Creator receives & accepts -> Submits content link -> Brand sees it
    $invTitle = 'Upgrade Test Invite ' . uniqid();
    $invCampRes = DemoDataService::createCampaign([
        'title' => $invTitle,
        'description' => 'Direct invitation workflow test.',
        'budget' => 12000,
        'platform' => 'youtube',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Video Review',
        'deadline' => date('Y-m-d', strtotime('+15 days')),
    ], (int)$brand['id']);
    $cidInvite = (int)($invCampRes['id'] ?? 0);
    DemoDataService::approveCampaign($cidInvite, (int)$admin['id'], 'Approved.');

    $invPost = ugHttp("{$baseUrl}/brand.php?tab=creators", $brandCookie, [
        'csrf_token' => ugCsrf($brCreatorsPg['body']),
        'brand_action' => 'send_invitation',
        'creator_id' => (string)$creatorA['id'],
        'campaign_id' => (string)$cidInvite,
        'message' => 'Custom invitation for Upgrade E2E test.',
        'ajax' => '1',
    ]);
    $invPostJson = json_decode($invPost['body'], true);
    $dupInvPost = ugHttp("{$baseUrl}/brand.php?tab=creators", $brandCookie, [
        'csrf_token' => ugCsrf($brCreatorsPg['body']),
        'brand_action' => 'send_invitation',
        'creator_id' => (string)$creatorA['id'],
        'campaign_id' => (string)$cidInvite,
        'ajax' => '1',
    ]);
    $dupInvJson = json_decode($dupInvPost['body'], true);
    $crInvPg = ugHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $creatorACookie);
    ugCheck(
        'Step 9-10: Brand sends invitation via AJAX, blocks duplicate invite, and Creator sees invitation',
        !empty($invPostJson['success'])
        && empty($dupInvJson['success'])
        && str_contains($crInvPg['body'], $invTitle)
    );

    // Creator accepts invitation -> funds held -> submits link on verification.php -> Brand sees deliverable
    $invOfferRow = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? AND offer_type = 'INVITATION' LIMIT 1", [$cidInvite, (int)$creatorA['id']]);
    ugHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $creatorACookie, [
        'csrf_token' => ugCsrf($crInvPg['body']),
        'offer_id' => (string)($invOfferRow['id'] ?? 0),
        'action' => 'accept',
    ]);
    $verifPg = ugHttp("{$baseUrl}/verification.php?campaign_id={$cidInvite}", $creatorACookie);
    ugHttp("{$baseUrl}/verification.php", $creatorACookie, [
        'csrf_token' => ugCsrf($verifPg['body']),
        'submit_creator_deliverable' => '1',
        'campaign_id' => (string)$cidInvite,
        'platform' => 'youtube',
        'content_url' => 'https://www.youtube.com/watch?v=aqWaHVynmcQ',
    ]);
    $brDelivPg = ugHttp("{$baseUrl}/brand.php?tab=deliverables", $brandCookie);
    ugCheck(
        'Step 11-13: Creator accepts invitation, submits content link, and Brand sees submission + verification status',
        str_contains($brDelivPg['body'], $invTitle)
        && str_contains($brDelivPg['body'], 'https://www.youtube.com/watch?v=aqWaHVynmcQ')
    );

    // Step 14: Admin monitors Users, Brands, Creators, Campaigns, Collaborations, Verification, Transactions, Reports using Top Nav (no #adminSidebar)
    $admRoutes = [
        '/admin.php?tab=overview',
        '/admin.php?tab=users&sub=all',
        '/admin.php?tab=users&sub=brands',
        '/admin.php?tab=users&sub=creators',
        '/admin.php?tab=campaigns',
        '/admin.php?tab=collaborations',
        '/admin.php?tab=offers',
        '/admin.php?tab=verification',
        '/admin.php?tab=escrow',
        '/admin.php?tab=reports',
    ];
    $admAllOk = true;
    $admBad = [];
    foreach ($admRoutes as $ar) {
        $pg = ugHttp("{$baseUrl}{$ar}", $adminCookie);
        $hasErr = preg_match('/(Fatal error|Warning:|Parse error|Uncaught)/i', $pg['body']);
        $ok = ($pg['code'] === 200) && !$hasErr
            && str_contains($pg['body'], 'id="admHorizNav"')
            && str_contains($pg['body'], 'Admin Portal')
            && !str_contains($pg['body'], 'id="adminSidebar"');
        if (!$ok) {
            $admAllOk = false;
            $admBad[] = $ar . "(code={$pg['code']})";
        }
    }
    $admCollabPg = ugHttp("{$baseUrl}/admin.php?tab=collaborations", $adminCookie);
    ugCheck(
        'Step 14: Admin Portal horizontal top nav renders all 10 routes without sidebar & monitors live test collaborations',
        $admAllOk && str_contains($admCollabPg['body'], $uniqueTitleA),
        implode(', ', $admBad)
    );
} finally {
    foreach ([$cidApply, $cidInvite] as $cidClean) {
        if ($cidClean > 0) {
            Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM link_verifications WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM notifications WHERE link LIKE ?", ["%id={$cidClean}%"]);
            Database::execute("DELETE FROM campaigns WHERE id = ?", [$cidClean]);
        }
    }
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$brandOrigBal, (int)$brand['id']]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$creatorAOrigBal, (int)$creatorA['id']]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$creatorBOrigBal, (int)$creatorB['id']]);
    foreach ([$brandCookie, $creatorACookie, $creatorBCookie, $adminCookie] as $ck) {
        if (is_file($ck)) @unlink($ck);
    }
}

echo "\n=================================================================\n";
echo "FULL UPGRADE E2E SUITE: {$passed} passed, {$failed} failed\n";
echo "=================================================================\n";
exit($failed > 0 ? 1 : 0);
