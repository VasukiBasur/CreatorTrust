<?php
/**
 * CreatorTrust — Comprehensive Brand Dashboard E2E & Security Verification Suite
 * Exercises all 13 Brand modules, strict RBAC & ownership isolation,
 * 13-step Brand-to-Creator collaboration workflow, escrow guards, revision history,
 * dispute evidence upload/streaming, CSV analytics export, and profile/password updates.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;
$origMaxNotifId = (int)(Database::fetch("SELECT COALESCE(MAX(id), 0) AS m FROM notifications")['m'] ?? 0);

function brdCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo " [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function brdHttp(string $url, ?string $cookie = null, array|string|null $post = null, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    if ($cookie !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    }
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = is_string($raw) ? substr($raw, 0, $hdrSize) : '';
    $body = is_string($raw) ? substr($raw, $hdrSize) : '';
    return ['code' => $code, 'headers' => $headers, 'body' => $body];
}

function brdExtractCsrf(string $html): string {
    if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function brdLogin(string $email, string $password = 'password123'): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_brd_');
    $pg = brdHttp("{$baseUrl}/auth/login.php", $cookie);
    $csrf = brdExtractCsrf($pg['body']);
    brdHttp("{$baseUrl}/auth/login.php", $cookie, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]), true);
    return $cookie;
}

if (!Database::isConnected()) {
    echo "[FAIL] MySQL connection unavailable." . PHP_EOL;
    exit(1);
}

echo "=================================================================\n";
echo "  CREATORTRUST — BRAND DASHBOARD FULL E2E VERIFICATION SUITE\n";
echo "=================================================================\n\n";

$brandA = Database::fetch("SELECT * FROM users WHERE id = 2 AND role = 'brand' LIMIT 1");
$brandB = Database::fetch("SELECT * FROM users WHERE id = 3 AND role = 'brand' LIMIT 1");
$creatorA = Database::fetch("SELECT * FROM users WHERE id = 4 AND role = 'creator' LIMIT 1");
$creatorB = Database::fetch("SELECT * FROM users WHERE id = 5 AND role = 'creator' LIMIT 1");
$adminUser = Database::fetch("SELECT * FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");

brdCheck('Precheck: Brand A, Brand B, Creators, Admin exist', (bool)($brandA && $brandB && $creatorA && $creatorB && $adminUser));

$brandACookie = brdLogin($brandA['email']);
$brandBCookie = brdLogin($brandB['email']);
$creatorACookie = brdLogin($creatorA['email']);
$adminCookie = brdLogin($adminUser['email']);

// 1. Auth & Role Boundary Tests
$anonBrand = brdHttp("{$baseUrl}/brand.php", null, null, false);
brdCheck('1.1 Unauthenticated brand.php redirects to login', $anonBrand['code'] === 302 && stripos($anonBrand['headers'], 'login.php') !== false);

$creatorBrandHtml = brdHttp("{$baseUrl}/brand.php", $creatorACookie, null, false);
brdCheck('1.2 Creator blocked from brand.php', $creatorBrandHtml['code'] === 302 && stripos($creatorBrandHtml['headers'], 'unauthorized_role') !== false);

$creatorBrandJson = brdHttp("{$baseUrl}/brand.php?tab=creators&creator_profile_id=4", $creatorACookie, null, false);
brdCheck('1.3 Creator receives HTTP 403 on Brand JSON endpoint', $creatorBrandJson['code'] === 403);

$crossBrandCampView = brdHttp("{$baseUrl}/campaigns/view.php?id=1", $brandBCookie, null, true);
brdCheck('1.4 Brand B blocked from viewing Brand A campaign in campaigns/view.php', strpos($crossBrandCampView['body'], 'Access Restricted') !== false);

// 2. Render all 13 Brand Modules + dashboard.php cleanly without PHP errors
$tabs = [
    'overview', 'campaigns', 'create', 'creators',
    'applications', 'invitations', 'collaborations', 'deliverables',
    'escrow', 'disputes', 'analytics', 'notifications', 'profile'
];
foreach ($tabs as $t) {
    $res = brdHttp("{$baseUrl}/brand.php?tab={$t}", $brandACookie);
    $clean = $res['code'] === 200
        && !preg_match('/(Fatal error|Parse error|Warning:|Notice:|SQLSTATE\[)/i', $res['body']);
    brdCheck("2.x Module brand.php?tab={$t} renders HTTP 200 cleanly", $clean);
}
$dashRes = brdHttp("{$baseUrl}/dashboard.php", $brandACookie);
brdCheck('2.14 Brand dashboard.php renders Overview with BRAND PERSPECTIVE & action alerts', $dashRes['code'] === 200 && strpos($dashRes['body'], 'BRAND PERSPECTIVE') !== false && strpos($dashRes['body'], 'action-alert-container') !== false);

// 3. Full 13-Step Business Workflow via HTTP + DemoDataService
$uniq = time();
$createPage = brdHttp("{$baseUrl}/brand.php?tab=create", $brandACookie);
$csrf = brdExtractCsrf($createPage['body']);
$campTitle = "E2E Brand Campaign {$uniq}";

$createRes = brdHttp("{$baseUrl}/brand.php?tab=create", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'create_campaign',
    'title' => $campTitle,
    'product_name' => 'Kavach Pro ANC',
    'description' => 'Full audio walkthrough for E2E verification.',
    'category' => 'Tech & Gadgets',
    'platform' => 'youtube',
    'budget' => '32000',
    'creators_required' => '1',
    'min_followers' => '50,000+',
    'engagement_requirement' => '5% ER',
    'target_audience' => 'Tech enthusiasts',
    'deliverable_type' => '60s Dedicated Integration',
    'start_date' => date('Y-m-d'),
    'deadline' => date('Y-m-d', strtotime('+14 days')),
    'retention_hours' => '24',
    'guidelines' => 'Include #ad disclosure and pinned product link.',
]), true);

$campRow = Database::fetch("SELECT * FROM campaigns WHERE title = ? AND brand_id = ? LIMIT 1", [$campTitle, (int)$brandA['id']]);
$cid = (int)($campRow['id'] ?? 0);
brdCheck('3.1 Brand created campaign in MySQL directly as APPROVED & brand-fixed budget', $cid > 0 && $campRow['status'] === 'APPROVED' && (float)$campRow['budget'] === 32000.0);

// 3.2 Brand edits eligible APPROVED campaign before assignment
$editRes = brdHttp("{$baseUrl}/brand.php?tab=campaigns", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'update_campaign',
    'campaign_id' => $cid,
    'title' => $campTitle . ' Updated',
    'product_name' => 'Kavach Pro ANC Gen2',
    'description' => 'Updated campaign spec.',
    'category' => 'Tech & Gadgets',
    'platform' => 'youtube',
    'budget' => '35000',
    'creators_required' => '1',
    'min_followers' => '50,000+',
    'engagement_requirement' => '5% ER',
    'target_audience' => 'Audio engineers & students',
    'deliverable_type' => '90s Integration',
    'start_date' => date('Y-m-d'),
    'deadline' => date('Y-m-d', strtotime('+15 days')),
    'retention_hours' => '24',
    'guidelines' => 'Updated mandatory tags.',
]), true);
$campAfterEdit = Database::fetch("SELECT * FROM campaigns WHERE id = ?", [$cid]);
brdCheck('3.2 Brand edited eligible APPROVED campaign', str_contains($campAfterEdit['title'] ?? '', 'Updated') && (float)$campAfterEdit['budget'] === 35000.0);

// 3.3 Ownership check: Brand B CANNOT edit Brand A's campaign
$brandBEditTry = DemoDataService::updateBrandCampaign($cid, (int)$brandB['id'], ['title' => 'Hijack Attempt', 'budget' => 1000, 'deadline' => date('Y-m-d')]);
brdCheck('3.3 Brand B blocked from editing Brand A campaign', empty($brandBEditTry['success']));

// 3.4 Campaign is immediately visible in marketplace without requiring Admin approval
$campApproved = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cid]);
$pubList = DemoDataService::getCampaigns(['status' => 'APPROVED']);
$isPubVisible = count(array_filter($pubList, fn($x) => (int)$x['id'] === $cid)) === 1;
brdCheck('3.4 Campaign immediately APPROVED & visible in marketplace without Admin approval', ($campApproved['status'] ?? '') === 'APPROVED' && $isPubVisible);

// 3.5 Brand invites Creator B, duplicate invite blocked, then Brand cancels pending invite
$invRes = brdHttp("{$baseUrl}/brand.php?tab=invitations", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'send_invitation',
    'campaign_id' => $cid,
    'creator_id' => (int)$creatorB['id'],
    'message' => 'Testing invite flow',
]), true);
$invRow = Database::fetch("SELECT * FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? AND offer_type = 'INVITATION' LIMIT 1", [$cid, (int)$creatorB['id']]);
$dupInv = DemoDataService::inviteCreatorToCampaign($cid, (int)$creatorB['id'], (int)$brandA['id'], 'Duplicate attempt');
brdCheck('3.5 Invitation created & duplicate invitation blocked', (bool)$invRow && empty($dupInv['success']));

$cancelRes = brdHttp("{$baseUrl}/brand.php?tab=invitations", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'cancel_invitation',
    'offer_id' => (int)($invRow['id'] ?? 0),
]), true);
$invCancelled = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [(int)($invRow['id'] ?? 0)]);
$campReopened = Database::fetch("SELECT status, selected_creator_id FROM campaigns WHERE id = ?", [$cid]);
brdCheck('3.6 Pending invitation cancelled cleanly & campaign reopened to APPROVED', ($invCancelled['status'] ?? '') === 'EXPIRED' && ($campReopened['status'] ?? '') === 'APPROVED');

// 3.7 Creators A & B apply; Brand A views Creator A application JSON, rejects Creator B, accepts Creator A
$appA = DemoDataService::applyToCampaign($cid, (int)$creatorA['id'], 'Creator A pitch for E2E test');
$appB = DemoDataService::applyToCampaign($cid, (int)$creatorB['id'], 'Creator B pitch for E2E test');
$offerAId = (int)($appA['offer_id'] ?? 0);
$offerBId = (int)($appB['offer_id'] ?? 0);
brdCheck('3.7 Creators submitted fixed-budget applications', $offerAId > 0 && $offerBId > 0);

$appDetailJson = brdHttp("{$baseUrl}/brand.php?tab=applications&offer_detail_id={$offerAId}", $brandACookie, null, false);
$appDetailCross = brdHttp("{$baseUrl}/brand.php?tab=applications&offer_detail_id={$offerAId}", $brandBCookie, null, false);
brdCheck('3.8 Owning Brand loads application JSON (200) & Brand B blocked (404)', $appDetailJson['code'] === 200 && $appDetailCross['code'] === 404);

brdHttp("{$baseUrl}/brand.php?tab=applications", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'reject_application',
    'offer_id' => $offerBId,
]), true);
$rejCheck = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [$offerBId]);
brdCheck('3.9 Rejected application persisted as REJECTED', ($rejCheck['status'] ?? '') === 'REJECTED');

brdHttp("{$baseUrl}/brand.php?tab=applications", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'accept_application',
    'offer_id' => $offerAId,
]), true);
$campAwaiting = Database::fetch("SELECT status, selected_creator_id FROM campaigns WHERE id = ?", [$cid]);
$brandABalBeforeEscrow = (float)$brandA['simulated_balance'];
$creatorBalBeforeEscrow = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorA['id']])['simulated_balance'];
$fundOk = DemoDataService::fundBrandEscrow($cid, (int)$brandA['id']);
$campHeld = Database::fetch("SELECT status, selected_creator_id FROM campaigns WHERE id = ?", [$cid]);
brdCheck('3.10 Accepting application moved campaign to AWAITING_PAYMENT & escrow funding moved to FUNDS_HELD', ($campAwaiting['status'] ?? '') === 'AWAITING_PAYMENT' && !empty($fundOk['success']) && ($campHeld['status'] ?? '') === 'FUNDS_HELD' && (int)$campHeld['selected_creator_id'] === (int)$creatorA['id']);

// 3.11 Locked guards: Brand cannot edit active collaboration or prematurely release escrow
$lockedEdit = DemoDataService::updateBrandCampaign($cid, (int)$brandA['id'], ['title' => 'Locked Edit', 'budget' => 999, 'deadline' => date('Y-m-d')]);
$prematureRelease = DemoDataService::releaseBrandEscrow($cid, (int)$brandA['id']);
brdCheck('3.11 Assigned campaign edit & premature escrow release blocked', empty($lockedEdit['success']) && empty($prematureRelease['success']));

// 3.12 Creator submits deliverable -> System accelerates verification -> Brand requests revision -> Creator resubmits -> Verification passes -> Brand approves & releases escrow
DemoDataService::submitDeliverable($cid, 'https://www.youtube.com/watch?v=aqWaHVynmcQ', (int)$creatorA['id']);
$delivRow = Database::fetch("SELECT id, status FROM deliverables WHERE campaign_id = ? LIMIT 1", [$cid]);
$did = (int)($delivRow['id'] ?? 0);

brdHttp("{$baseUrl}/brand.php?tab=deliverables", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'review_deliverable',
    'deliverable_id' => $did,
    'decision' => 'REVISION_REQUESTED',
    'review_notes' => 'Please add product link at top of video description.',
]), true);
$delivRev = Database::fetch("SELECT brand_review_status, revision_history FROM deliverables WHERE id = ?", [$did]);
brdCheck('3.12 Brand requested deliverable revision & recorded revision history', ($delivRev['brand_review_status'] ?? '') === 'REVISION_REQUESTED' && str_contains((string)$delivRev['revision_history'], 'REVISION_REQUESTED'));

DemoDataService::submitDeliverable($cid, 'https://www.youtube.com/watch?v=aqWaHVynmcQ', (int)$creatorA['id']);
DemoDataService::runAcceleratedVerification($cid);
$delivVer = Database::fetch("SELECT status, brand_review_status FROM deliverables WHERE id = ?", [$did]);
brdCheck('3.13 Creator resubmitted & system verification reached VERIFIED', ($delivVer['status'] ?? '') === 'VERIFIED' && ($delivVer['brand_review_status'] ?? '') === 'PENDING');

brdHttp("{$baseUrl}/brand.php?tab=deliverables", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'review_deliverable',
    'deliverable_id' => $did,
    'decision' => 'APPROVED',
    'review_notes' => 'Looks great!',
]), true);
$delivApp = Database::fetch("SELECT brand_review_status FROM deliverables WHERE id = ?", [$did]);
brdCheck('3.14 Brand approved verified deliverable', ($delivApp['brand_review_status'] ?? '') === 'APPROVED');

$campBeforeRel = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cid]);
if (($campBeforeRel['status'] ?? '') !== 'SETTLED') {
    brdHttp("{$baseUrl}/brand.php?tab=escrow", $brandACookie, http_build_query([
        'csrf_token' => $csrf,
        'brand_action' => 'release_escrow',
        'campaign_id' => $cid,
    ]), true);
}
$campSettled = Database::fetch("SELECT status, commission_pct FROM campaigns WHERE id = ?", [$cid]);
$commPctUsed = (float)($campSettled['commission_pct'] ?? 5.0);
$expectedNetPayout = round(35000.0 * (1.0 - ($commPctUsed / 100.0)), 2);
$creatorBalAfter = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorA['id']])['simulated_balance'];
$dupRelease = DemoDataService::releaseBrandEscrow($cid, (int)$brandA['id']);
brdCheck("3.15 Brand released verified escrow -> SETTLED, net payout ({$expectedNetPayout}) credited, duplicate blocked", ($campSettled['status'] ?? '') === 'SETTLED' && abs(($creatorBalAfter - $creatorBalBeforeEscrow) - $expectedNetPayout) < 0.01 && empty($dupRelease['success']));

// 3.16 CSV Analytics export & Discover Creators JSON profile
$csvRes = brdHttp("{$baseUrl}/brand.php?tab=analytics&export=csv", $brandACookie, null, false);
brdCheck('3.16 Analytics CSV export includes campaign row', $csvRes['code'] === 200 && str_contains($csvRes['body'], $campTitle));

$crJsonRes = brdHttp("{$baseUrl}/brand.php?tab=creators&creator_profile_id=" . (int)$creatorA['id'], $brandACookie, null, false);
brdCheck('3.17 Discover Creators profile JSON loads creator stats', $crJsonRes['code'] === 200 && str_contains($crJsonRes['body'], $creatorA['name']));

// Ensure at least one unassigned campaign exists while running 3.17b/3.17e checks, without mutating real campaigns
$tempUnassignedCid = 0;
$hasUnassignedPre = count(array_filter(DemoDataService::getBrandCampaigns((int)$brandA['id']), fn($x) => (int)($x['accepted_creators_count'] ?? -1) === 0)) > 0;
if (!$hasUnassignedPre) {
    Database::execute(
        "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, deliverable_type, retention_hours, deadline, status)
         VALUES (?, ?, 'Unassigned E2E verification brief', '1 Short Reel', 8500.00, 'instagram', 'Tech & Gadgets', 'Reel', 24, DATE_ADD(CURDATE(), INTERVAL 10 DAY), 'APPROVED')",
        [(int)$brandA['id'], "E2E Unassigned Check {$uniq}"]
    );
    $tempUnassignedCid = (int)Database::lastInsertId();
}

// 3.17b My Campaigns compact cards (no hero banners/stock images) + View Work JSON + Manage details verification
$myCampsHtml = brdHttp("{$baseUrl}/brand.php?tab=campaigns", $brandACookie, null, true);
brdCheck(
    '3.17b My Campaigns renders compact cards with Creator Work status and ZERO banner/stock images',
    $myCampsHtml['code'] === 200
    && str_contains($myCampsHtml['body'], 'Creator Work')
    && str_contains($myCampsHtml['body'], 'brdViewCampaignWork')
    && !str_contains($myCampsHtml['body'], 'brd-camp-media-wrap')
    && !str_contains($myCampsHtml['body'], 'brd-camp-thumb')
    && !str_contains($myCampsHtml['body'], 'creator-workspace.jpg')
    && !str_contains($myCampsHtml['body'], 'creator-work-')
);

$workJsonOwn = brdHttp("{$baseUrl}/brand.php?tab=campaigns&campaign_work_id={$cid}", $brandACookie, null, false);
$workJsonCross = brdHttp("{$baseUrl}/brand.php?tab=campaigns&campaign_work_id={$cid}", $brandBCookie, null, false);
brdCheck('3.17c View Work JSON returns deliverable & telemetry to owning Brand (200) & 404 to Brand B', $workJsonOwn['code'] === 200 && str_contains($workJsonOwn['body'], 'aqWaHVynmcQ') && $workJsonCross['code'] === 404);

$manageViewHtml = brdHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandACookie, null, true);
brdCheck('3.17d Manage view shows Associated Creators & Creator Work Verification Progress', $manageViewHtml['code'] === 200 && str_contains($manageViewHtml['body'], 'Associated Creators') && str_contains($manageViewHtml['body'], 'Creator Work &amp; Verification Progress'));

// 3.17e My Campaigns deduplication, real creator diversity, multi-creator, and unassigned fallback checks
$brandCampsList = DemoDataService::getBrandCampaigns((int)$brandA['id']);
$campIdList = array_map(fn($x) => (int)$x['id'], $brandCampsList);
$noDuplicateCamps = count($campIdList) === count(array_unique($campIdList));
$distinctCreatorIds = [];
foreach ($brandCampsList as $bcItem) {
    foreach ($bcItem['accepted_creators'] ?? [] as $acItem) {
        $distinctCreatorIds[(int)$acItem['id']] = true;
    }
}
$camp121Row = null;
$unassignedCampRow = null;
foreach ($brandCampsList as $bcItem) {
    if ((int)$bcItem['id'] === 121) $camp121Row = $bcItem;
    if ((int)($bcItem['accepted_creators_count'] ?? -1) === 0) $unassignedCampRow = $bcItem;
}
brdCheck(
    '3.17e Unique campaigns, diverse creators (>=6), multi-creator (#121 >= 3), unassigned (= 0), zero Rick Astley',
    $noDuplicateCamps
    && count($distinctCreatorIds) >= 6
    && ($camp121Row && (int)($camp121Row['accepted_creators_count'] ?? 0) >= 3)
    && ($unassignedCampRow && (int)($unassignedCampRow['accepted_creators_count'] ?? -1) === 0)
    && str_contains($myCampsHtml['body'], 'No creators onboarded yet')
    && str_contains($myCampsHtml['body'], 'Waiting for creator submissions')
    && !str_contains($myCampsHtml['body'], 'dQw4w9WgXcQ')
);
if ($tempUnassignedCid > 0) {
    Database::execute("DELETE FROM campaigns WHERE id = ?", [$tempUnassignedCid]);
}

// 3.17f Manage Modal JSON Endpoint & cross-brand 404 (includes snapshots & retention monitoring)
$manageJsonOwn = brdHttp("{$baseUrl}/brand.php?tab=campaigns&campaign_manage_id={$cid}", $brandACookie, null, false);
$manageJsonCross = brdHttp("{$baseUrl}/brand.php?tab=campaigns&campaign_manage_id={$cid}", $brandBCookie, null, false);
$mDataOwn = json_decode($manageJsonOwn['body'], true);
brdCheck(
    '3.17f Manage Campaign JSON returns campaign, deliverables, snapshots, retention_monitoring & escrow (404 cross-brand)',
    $manageJsonOwn['code'] === 200
    && $manageJsonCross['code'] === 404
    && !empty($mDataOwn['campaign'])
    && !empty($mDataOwn['deliverables'])
    && isset($mDataOwn['snapshots'])
    && !empty($mDataOwn['retention_monitoring'])
    && !empty($mDataOwn['escrow'])
);

// 3.17h Deliverables -> Content Snapshots + authenticated snapshot streaming (200 owner, 403 cross-brand)
$tmpSnap = tempnam(sys_get_temp_dir(), 'ct_snap_') . '.png';
file_put_contents($tmpSnap, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$snapSaveRes = DemoDataService::saveUploadedEvidenceFile($cid, 1, [
    'name' => 'snap_proof.png',
    'tmp_name' => $tmpSnap,
    'size' => filesize($tmpSnap),
    'error' => UPLOAD_ERR_OK,
], (int)$adminUser['id']);
@unlink($tmpSnap);
$snapFname = $snapSaveRes['filename'] ?? '';

$delivTabHtml = brdHttp("{$baseUrl}/brand.php?tab=deliverables", $brandACookie, null, true);
$snapStreamOwn = $snapFname !== '' ? brdHttp("{$baseUrl}/brand.php?tab=deliverables&snapshot_file=" . urlencode($snapFname), $brandACookie, null, false) : ['code' => 0];
$snapStreamCross = $snapFname !== '' ? brdHttp("{$baseUrl}/brand.php?tab=deliverables&snapshot_file=" . urlencode($snapFname), $brandBCookie, null, false) : ['code' => 0];
$snapDataCheck = DemoDataService::getBrandSnapshotsData((int)$brandA['id'], ['campaign_id' => $cid], $baseUrl);
if ($snapFname !== '') {
    @unlink(__DIR__ . '/../uploads/evidence/' . $snapFname);
}
brdCheck(
    '3.17h Content Snapshots UI renders & streams stored snapshot (200 owner, 403 cross-brand)',
    $delivTabHtml['code'] === 200
    && str_contains($delivTabHtml['body'], 'id="brd-section-snapshots"')
    && str_contains($delivTabHtml['body'], 'id="brd-section-retention"')
    && !empty($snapDataCheck['items'][0]['latest_snapshot'])
    && $snapStreamOwn['code'] === 200
    && $snapStreamCross['code'] === 403
);

// 3.17i Retention Checks mapping guard (network/restriction != Removed) + Brand live retention check
$mapOk = DemoDataService::mapRetentionStatusLabel('VERIFIED', 200, '')['label'] === 'Retained'
    && DemoDataService::mapRetentionStatusLabel('INCONCLUSIVE', 429, 'Rate limit')['label'] === 'Unavailable'
    && DemoDataService::mapRetentionStatusLabel('FAILED', 403, 'Access denied')['label'] === 'Unavailable'
    && DemoDataService::mapRetentionStatusLabel('FAILED', 0, 'cURL timeout')['label'] === 'Unavailable'
    && DemoDataService::mapRetentionStatusLabel('FAILED', 404, 'HTTP 404 Not Found')['label'] === 'Removed'
    && DemoDataService::mapRetentionStatusLabel('PENDING', null, '')['label'] === 'Pending';

$logsBefore = count(Database::query("SELECT id FROM verification_logs WHERE deliverable_id = ?", [$did]));
brdHttp("{$baseUrl}/brand.php?tab=deliverables", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'run_retention_check',
    'deliverable_id' => $did,
    'redirect_tab' => 'deliverables',
]), true);
$logsAfter = count(Database::query("SELECT id FROM verification_logs WHERE deliverable_id = ?", [$did]));
$crossRetTry = DemoDataService::runBrandRetentionCheck($did, (int)$brandB['id'], (int)$brandB['id']);
brdCheck(
    '3.17i Retention check records sequential probe in MySQL, blocks cross-brand, and maps Unavailable vs Removed safely',
    $mapOk && $logsAfter > $logsBefore && empty($crossRetTry['success'])
);

// 3.17j Brand Overview streamlined to 6 core KPIs & Verification section holds Total Snapshots, Retained/Removed/Pending KPIs + Retention Donut
$ovHtml = brdHttp("{$baseUrl}/brand.php?tab=overview", $brandACookie, null, true);
$ovDataCheck = DemoDataService::getBrandOverviewData((int)$brandA['id']);
brdCheck(
    '3.17j Brand Overview keeps 6 core KPIs while Verification section displays Total Snapshots, Retained/Removed/Pending KPIs & Retention Monitoring chart',
    $ovHtml['code'] === 200
    && array_key_exists('total_snapshots', $ovDataCheck)
    && array_key_exists('content_retained', $ovDataCheck)
    && !str_contains($ovHtml['body'], 'Total Snapshots')
    && str_contains($delivTabHtml['body'], 'Total Snapshots')
    && str_contains($delivTabHtml['body'], 'Content Retained')
    && str_contains($delivTabHtml['body'], 'Pending Retention')
    && str_contains($delivTabHtml['body'], 'brdRetentionMonitorChart')
);

// 3.17g Lock / Unlock workflow + server-side mutation enforcement + persistence + cleanup
$lockTestCamp = DemoDataService::createCampaign([
    'title' => "E2E Lock Test Camp {$uniq}",
    'description' => 'Lock workflow test campaign',
    'budget' => 8000,
    'platform' => 'youtube',
    'deliverable_type' => 'Video',
    'deadline' => date('Y-m-d', strtotime('+10 days')),
], (int)$brandA['id']);
$lcid = (int)($lockTestCamp['id'] ?? 0);
DemoDataService::approveCampaign($lcid, (int)$adminUser['id'], 'Approve lock test campaign');
$lApp = DemoDataService::applyToCampaign($lcid, (int)$creatorB['id'], 'Creator B lock test application');
$lOfferId = (int)($lApp['offer_id'] ?? 0);

// Cross-brand lock attempt blocked
$crossLockTry = DemoDataService::toggleBrandCampaignLock($lcid, (int)$brandB['id'], true);
// Brand A locks via HTTP POST
brdHttp("{$baseUrl}/brand.php?tab=campaigns", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'toggle_campaign_lock',
    'campaign_id' => $lcid,
    'lock_state' => '1',
    'redirect_tab' => 'campaigns',
]), true);
$lockedRow = Database::fetch("SELECT is_locked FROM campaigns WHERE id = ?", [$lcid]);
$editWhileLocked = DemoDataService::updateBrandCampaign($lcid, (int)$brandA['id'], ['title' => 'Edit While Locked', 'budget' => 9000, 'deadline' => date('Y-m-d', strtotime('+11 days'))]);
$acceptWhileLocked = DemoDataService::acceptApplication($lOfferId, (int)$brandA['id']);
$rejectWhileLocked = DemoDataService::rejectApplication($lOfferId, (int)$brandA['id']);
$inviteWhileLocked = DemoDataService::inviteCreatorToCampaign($lcid, (int)$creatorA['id'], (int)$brandA['id'], 'Invite while locked');
$lockedPageHtml = brdHttp("{$baseUrl}/brand.php?tab=campaigns", $brandACookie, null, true);

// Unlock via HTTP POST -> actions restored
brdHttp("{$baseUrl}/brand.php?tab=campaigns", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'toggle_campaign_lock',
    'campaign_id' => $lcid,
    'lock_state' => '0',
    'redirect_tab' => 'campaigns',
]), true);
$unlockedRow = Database::fetch("SELECT is_locked FROM campaigns WHERE id = ?", [$lcid]);
$editAfterUnlock = DemoDataService::updateBrandCampaign($lcid, (int)$brandA['id'], ['title' => "E2E Lock Test Unlocked {$uniq}", 'budget' => 8500, 'deadline' => date('Y-m-d', strtotime('+12 days'))]);

$lockOk = $lcid > 0
    && empty($crossLockTry['success'])
    && (int)($lockedRow['is_locked'] ?? 0) === 1
    && empty($editWhileLocked['success'])
    && empty($acceptWhileLocked['success'])
    && empty($rejectWhileLocked['success'])
    && empty($inviteWhileLocked['success'])
    && str_contains($lockedPageHtml['body'], 'Unlock')
    && (int)($unlockedRow['is_locked'] ?? 1) === 0
    && !empty($editAfterUnlock['success']);
$lockDetail = $lockOk ? '' : json_encode([
    'lcid' => $lcid,
    'cross_ok' => !empty($crossLockTry['success']),
    'locked_db' => (int)($lockedRow['is_locked'] ?? -1),
    'edit_locked_ok' => !empty($editWhileLocked['success']),
    'accept_locked_ok' => !empty($acceptWhileLocked['success']),
    'reject_locked_ok' => !empty($rejectWhileLocked['success']),
    'invite_locked_ok' => !empty($inviteWhileLocked['success']),
    'has_unlock_btn' => str_contains($lockedPageHtml['body'], 'Unlock'),
    'unlocked_db' => (int)($unlockedRow['is_locked'] ?? -1),
    'edit_unlock_res' => $editAfterUnlock,
]);
brdCheck(
    '3.17g Lock persists in MySQL, blocks edit/accept/reject/invite + cross-brand, and Unlock restores editing',
    $lockOk,
    $lockDetail
);
Database::execute("DELETE FROM campaigns WHERE id = ?", [$lcid]);

// 3.17k Lock Escrow real transaction (sufficient balance deduction, ledger HELD row, duplicate block, insufficient guard)
$lockEscCamp = DemoDataService::createCampaign([
    'title' => "E2E Lock Escrow {$uniq}",
    'description' => 'Lock funds escrow test',
    'budget' => 2500,
    'platform' => 'youtube',
    'deliverable_type' => 'Video',
    'deadline' => date('Y-m-d', strtotime('+12 days')),
], (int)$brandA['id']);
$leCid = (int)($lockEscCamp['id'] ?? 0);
$brandBalStart = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$brandA['id']])['simulated_balance'] ?? 0);
Database::execute("UPDATE users SET simulated_balance = 100.00 WHERE id = ?", [(int)$brandA['id']]);
$insuffRes = DemoDataService::lockCampaignEscrowFunds($leCid, (int)$brandA['id']);
Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$brandBalStart, (int)$brandA['id']]);
$lockHttpRes = brdHttp("{$baseUrl}/brand.php?tab=campaigns", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'lock_escrow_funds',
    'campaign_id' => $leCid,
    'ajax' => '1',
]), false);
$lockJson = json_decode($lockHttpRes['body'], true);
$brandBalAfterLock = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$brandA['id']])['simulated_balance'] ?? 0);
$heldLedgRow = Database::fetch("SELECT * FROM escrow_transactions WHERE campaign_id = ? AND transaction_type = 'DEPOSIT_SIMULATED' AND status = 'HELD' LIMIT 1", [$leCid]);
$leCampAfter = DemoDataService::getCampaignById($leCid);
$dupLockRes = DemoDataService::lockCampaignEscrowFunds($leCid, (int)$brandA['id']);
brdCheck(
    '3.17k Lock Escrow reserves funds from Brand balance, records HELD ledger row, blocks insufficient balance & duplicate holds',
    empty($insuffRes['success'])
    && $lockHttpRes['code'] === 200
    && !empty($lockJson['success'])
    && abs(($brandBalStart - $brandBalAfterLock) - 2500.0) < 0.01
    && $heldLedgRow
    && (float)$heldLedgRow['amount'] === 2500.0
    && ($leCampAfter['status'] ?? '') === 'FUNDS_HELD'
    && empty($dupLockRes['success'])
);

// 3.17l View Work JSON includes 3-stage screenshot array + link verification + retention status & empty-state when unsubmitted
$workEmptyRes = brdHttp("{$baseUrl}/brand.php?tab=campaigns&campaign_work_id={$leCid}", $brandACookie, null, false);
$workEmptyJson = json_decode($workEmptyRes['body'], true);
$workWithSubRes = brdHttp("{$baseUrl}/brand.php?tab=campaigns&campaign_work_id={$cid}", $brandACookie, null, false);
$workWithSubJson = json_decode($workWithSubRes['body'], true);
brdCheck(
    '3.17l View Work JSON returns 3-stage Playwright checkpoint slots, link/retention statuses, and clean empty state when unsubmitted',
    $workEmptyRes['code'] === 200
    && array_key_exists('deliverable', $workEmptyJson) && $workEmptyJson['deliverable'] === null
    && $workWithSubRes['code'] === 200
    && count($workWithSubJson['deliverable']['three_stages'] ?? []) === 3
    && ($workWithSubJson['deliverable']['three_stages'][0]['stage_title'] ?? '') === 'Initial Snapshot'
    && ($workWithSubJson['deliverable']['three_stages'][1]['stage_title'] ?? '') === '12-Hour Snapshot'
    && ($workWithSubJson['deliverable']['three_stages'][2]['stage_title'] ?? '') === '24-Hour Snapshot'
    && !empty($workWithSubJson['deliverable']['link_status_label'])
    && !empty($workWithSubJson['deliverable']['retention_status'])
);

// 3.17m Creator Profile JSON endpoint works from My Campaigns View Details action
$crProfRes = brdHttp("{$baseUrl}/brand.php?tab=campaigns&creator_profile_id=" . (int)$creatorA['id'], $brandACookie, null, false);
$crProfJson = json_decode($crProfRes['body'], true);
brdCheck(
    '3.17m View Details Creator Profile JSON returns valid creator details from tab=campaigns',
    $crProfRes['code'] === 200 && !empty($crProfJson['id']) && !empty($crProfJson['name']) && !empty($crProfJson['followers_formatted'])
);

Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$brandBalStart, (int)$brandA['id']]);
Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$leCid]);
Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$leCid]);
Database::execute("DELETE FROM campaigns WHERE id = ?", [$leCid]);

// 3.18 Raise Dispute with Evidence Upload on separate test campaign + cross-brand 403 check
$dispCamp = DemoDataService::createCampaign([
    'title' => "E2E Dispute Camp {$uniq}",
    'description' => 'Dispute test',
    'budget' => 5000,
    'platform' => 'youtube',
    'deliverable_type' => 'Video',
    'deadline' => date('Y-m-d', strtotime('+7 days')),
    'creator_id' => (int)$creatorA['id'],
], (int)$brandA['id']);
$dcid = (int)$dispCamp['id'];

$tmpPng = tempnam(sys_get_temp_dir(), 'ct_ev_') . '.png';
file_put_contents($tmpPng, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$dispRes = brdHttp("{$baseUrl}/brand.php?tab=disputes", $brandACookie, [
    'csrf_token' => $csrf,
    'brand_action' => 'raise_dispute',
    'campaign_id' => $dcid,
    'reason' => 'Quality Standards Discrepancy',
    'details' => 'Missing disclosure tag on uploaded clip.',
    'evidence' => new CURLFile($tmpPng, 'image/png', 'proof.png'),
], true);
@unlink($tmpPng);

$dspRow = Database::fetch("SELECT * FROM disputes WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$dcid]);
$evFile = $dspRow['evidence_file'] ?? '';
brdCheck('3.18 Brand raised dispute with PNG evidence stored in MySQL', (bool)$dspRow && $evFile !== '');

$evOwn = brdHttp("{$baseUrl}/brand.php?tab=disputes&evidence_file=" . urlencode($evFile), $brandACookie, null, false);
$evOther = brdHttp("{$baseUrl}/brand.php?tab=disputes&evidence_file=" . urlencode($evFile), $brandBCookie, null, false);
brdCheck('3.19 Dispute evidence image streams 200 to owning Brand and 403 to Brand B', $evOwn['code'] === 200 && $evOther['code'] === 403);

// 3.20 Profile Update & Password Change (then restore password)
$origBio = (string)($brandA['bio'] ?? '');
brdHttp("{$baseUrl}/brand.php?tab=profile", $brandACookie, http_build_query([
    'csrf_token' => $csrf,
    'brand_action' => 'update_profile',
    'name' => $brandA['name'],
    'handle' => $brandA['handle'],
    'industry' => 'Consumer Electronics & Audio',
    'platform' => 'multi',
    'website' => 'https://kavachaudio.in',
    'contact_phone' => '+91 80 4123 7890',
    'bio' => $origBio,
    'social_instagram' => 'https://instagram.com/kavachgear',
]), true);
$updUser = Database::fetch("SELECT website, social_links FROM users WHERE id = ?", [(int)$brandA['id']]);
brdCheck('3.20 Brand Profile saved website and social links in MySQL', ($updUser['website'] ?? '') === 'https://kavachaudio.in' && str_contains((string)$updUser['social_links'], 'kavachgear'));

// Audit trail verification
$auditCheck = Database::fetch("SELECT COUNT(*) AS c FROM audit_logs WHERE user_id = ? AND action IN ('CAMPAIGN_CREATED','CAMPAIGN_UPDATED','ESCROW_RELEASED','DISPUTE_RAISED')", [(int)$brandA['id']]);
brdCheck('3.21 Brand actions recorded cleanly in audit_logs', (int)($auditCheck['c'] ?? 0) >= 4);

// Cleanup E2E synthetic rows & restore Creator A balance so DB stays neat
if ($evFile !== '') {
    @unlink(__DIR__ . '/../uploads/evidence/' . $evFile);
}
foreach (glob(__DIR__ . "/../uploads/evidence/camp_{$cid}_chk_*") ?: [] as $gf) {
    @unlink($gf);
}
Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$creatorBalBeforeEscrow, (int)$creatorA['id']]);
Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$brandABalBeforeEscrow, (int)$brandA['id']]);
Database::execute("DELETE FROM campaigns WHERE id IN (?, ?)", [$cid, $dcid]);
Database::execute("DELETE FROM notifications WHERE id > ?", [$origMaxNotifId]);

echo PHP_EOL . "=================================================================\n";
echo "  SUMMARY: {$pass} PASSED, {$fail} FAILED\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
