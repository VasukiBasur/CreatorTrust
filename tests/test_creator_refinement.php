<?php
/**
 * CreatorTrust — Creator Dashboard Refinement & Interactive Workflows Verification
 * Tests live HTTP responses (localhost:8000) and live MySQL PDO persistence.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../includes/format_helper.php';

$baseUrl = 'http://localhost:8000';
$passed = 0;
$failed = 0;

function ok(bool $cond, string $label, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail ? " :: {$detail}" : '') . "\n";
    }
}

function httpReq(string $url, string $cookieFile, array $post = null): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $effUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $err = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'url' => $effUrl, 'body' => (string)$body, 'err' => $err];
}

function extractCsrf(string $html): string {
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/i', $html, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }
    return '';
}

function loginAs(string $email, string $password, string $cookieFile): bool {
    global $baseUrl;
    if (file_exists($cookieFile)) @unlink($cookieFile);
    $get = httpReq("{$baseUrl}/auth/login.php", $cookieFile);
    $csrf = extractCsrf($get['body']);
    $res = httpReq("{$baseUrl}/auth/login.php", $cookieFile, [
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]);
    return str_contains($res['url'], 'dashboard.php') || str_contains($res['url'], 'admin.php');
}

function hasNoPhpErrors(string $html): bool {
    return !preg_match('/Fatal error|Parse error|Warning:|Notice:|Uncaught\s+\w*Exception/i', $html);
}

$creatorCookie = sys_get_temp_dir() . '/ct_creator_ref_cookie.txt';
$brandCookie   = sys_get_temp_dir() . '/ct_brand_ref_cookie.txt';
$adminCookie   = sys_get_temp_dir() . '/ct_admin_ref_cookie.txt';

echo "=== Creator Dashboard Refinement Verification ===\n";

ok(Database::isConnected(), 'MySQL PDO database connected');

// 1. Avatar Helper Checks
$svgAvatar = crtAvatarUrl('', 'Vikram Fitness', 10);
ok(str_starts_with($svgAvatar, 'data:image/svg+xml;charset=UTF-8,') && str_contains(rawurldecode($svgAvatar), 'VF'),
    'crtAvatarUrl generates unique SVG initials avatar when DB avatar missing');
$dbAvatar = crtAvatarUrl('https://images.unsplash.com/photo-1506794778202-cad84cf45f1d?w=150', 'Aarav', 4);
ok($dbAvatar === 'https://images.unsplash.com/photo-1506794778202-cad84cf45f1d?w=150',
    'crtAvatarUrl preserves actual DB avatar URL when present');

// 1b. Local Chart.js & SVG Assets Check
$chartJsRes = httpReq("{$baseUrl}/assets/js/chart.umd.min.js", $creatorCookie);
ok($chartJsRes['code'] === 200 && strlen($chartJsRes['body']) > 100000, 'Local Chart.js UMD bundle loads HTTP 200');
foreach (['brand-nykaa.svg', 'brand-mamaearth.svg', 'brand-zara.svg', 'brand-chanel.svg', 'brand-samsung.svg', 'brand-boat.svg', 'brand-puma.svg', 'brand-lakme.svg', 'brand-minimalist.svg', 'brand-cocacola.svg', 'brand-myntra.svg', 'prod-nykaa.jpg', 'prod-mamaearth.jpg', 'prod-zara.jpg', 'prod-chanel.jpg', 'prod-samsung.jpg', 'prod-boat.jpg', 'prod-puma.jpg', 'prod-lakme.jpg', 'prod-minimalist.jpg', 'prod-cocacola.jpg', 'prod-myntra.jpg'] as $imgFile) {
    $imgR = httpReq("{$baseUrl}/assets/images/{$imgFile}", $creatorCookie);
    ok($imgR['code'] === 200 && strlen($imgR['body']) > 200, "Local asset assets/images/{$imgFile} loads HTTP 200");
}

// 2. Creator Login & Overview + Simplified 8-Item Sidebar + Header Bell/Profile Menu + Real Charts
$loggedIn = loginAs('sarah_creates@creator.io', 'password123', $creatorCookie);
ok($loggedIn, 'Creator (sarah_creates@creator.io, ID 4) logged in');

foreach (['monthly', 'weekly', 'yearly'] as $period) {
    $ov = httpReq("{$baseUrl}/dashboard.php?period={$period}", $creatorCookie);
    ok($ov['code'] === 200 && hasNoPhpErrors($ov['body']), "Overview period={$period} renders 200 without PHP errors");
    ok(str_contains($ov['body'], 'crtEarningsChart') && str_contains($ov['body'], 'crtCollaborationChart') && str_contains($ov['body'], 'crtApplicationsChart'),
        "Overview period={$period} renders all 3 Chart.js canvases (Line, Doughnut, Bar)");
    ok(str_contains($ov['body'], 'Monthly Earnings') && str_contains($ov['body'], 'Application Status') && str_contains($ov['body'], 'Collaboration Status'),
        "Overview period={$period} renders exact chart headings");
    ok(str_contains($ov['body'], 'data-crt-count='), "Overview period={$period} includes animated KPI counter attributes");
}

$dashHtml = httpReq("{$baseUrl}/dashboard.php", $creatorCookie)['body'];
$navStart = strpos($dashHtml, 'id="crtHorizNav"');
$navSlice = $navStart !== false ? substr($dashHtml, $navStart, 9000) : '';
$expectedLinks = ['Overview', 'Campaigns', 'Discover Campaigns', 'My Applications', 'Collaborations', 'My Invitations', 'My Collaborations', 'My Contracts', 'Deliverables', 'Content &amp; Deliverables', 'Submission History', 'Finance', 'Earnings &amp; Escrow', 'Profile'];
$allNavPresent = ($navStart !== false) && !str_contains($dashHtml, 'id="appSidebar"');
foreach ($expectedLinks as $lbl) {
    if (!str_contains($navSlice, $lbl)) $allNavPresent = false;
}
$removedItemsAbsent = !str_contains($navSlice, 'Live SSRF')
    && !str_contains($navSlice, 'Run Verification Probe')
    && !str_contains($navSlice, '<span>Disputes</span>');
ok($allNavPresent && $removedItemsAbsent, 'Creator uses horizontal top nav without left sidebar or Brand verification controls');
ok(str_contains($dashHtml, 'crtProfileDropdown') && str_contains($dashHtml, 'settings.php') && str_contains($dashHtml, 'notifications.php'),
    'Header exposes Notifications bell and Profile dropdown Settings link');
ok(!str_contains($dashHtml, 'Recent Activity') && !str_contains($dashHtml, 'Quick Actions') && str_contains($dashHtml, 'Recent Campaigns') && str_contains($dashHtml, 'Pending Tasks'),
    'Overview streamlined to KPIs, 3 charts, Recent Campaigns, and Pending Tasks');

$chartsMonthly = DemoDataService::getCreatorChartsData(4, 'monthly');
$chartsWeekly  = DemoDataService::getCreatorChartsData(4, 'weekly');
$chartsYearly  = DemoDataService::getCreatorChartsData(4, 'yearly');
ok(count($chartsWeekly['earnings']['labels']) === 7 && count($chartsMonthly['earnings']['labels']) === 6 && count($chartsYearly['earnings']['labels']) === 3,
    'Chart analytics backend returns accurate 7-day / 6-month / 3-year buckets from MySQL');

// 3. Separated New Invitations, My Applications & Rejected/Expired + Clean Realistic Volume
$appsPage = httpReq("{$baseUrl}/campaigns/offers.php?tab=applications", $creatorCookie);
ok($appsPage['code'] === 200 && hasNoPhpErrors($appsPage['body']), 'My Applications loads cleanly');
ok(str_contains($appsPage['body'], 'data-crt-collection="offers_applications"') && str_contains($appsPage['body'], 'data-crt-per-page="15"') && str_contains($appsPage['body'], 'data-crt-view-btn="table"'),
    'My Applications enforces 15-per-page limit with Card/Table toggle + Search/Filter controls');
ok(str_contains($appsPage['body'], 'Kavach Audio Gear') && str_contains($appsPage['body'], 'Rejected / Expired Applications') && str_contains($appsPage['body'], 'data-crt-filter-pill="rejected_expired"'),
    'My Applications shows realistic startup brands and separated Rejected/Expired segment');
ok(!str_contains($appsPage['body'], '[Demo]') && !str_contains($appsPage['body'], '(Demo)') && !str_contains($appsPage['body'], 'Simulated Demo'),
    'My Applications cleanly removes [Demo] and (Demo) labels from visible UI');
ok(str_contains($appsPage['body'], 'photo-1506794778202-cad84cf45f1d') && !str_contains($appsPage['body'], 'photo-1535713875002-d1d0cf377fde'),
    'My Applications displays actual logged-in Creator avatar consistently without hardcoded fallback');
ok(str_contains($appsPage['body'], 'crtOfferDetailModal'), 'My Applications includes View Details modal');

$invPage = httpReq("{$baseUrl}/campaigns/offers.php?tab=invitations", $creatorCookie);
ok($invPage['code'] === 200 && hasNoPhpErrors($invPage['body']), 'Brand Invitations loads cleanly');
ok(str_contains($invPage['body'], 'data-crt-collection="offers_invitations"') && str_contains($invPage['body'], 'data-crt-per-page="15"') && str_contains($invPage['body'], 'data-crt-view-btn="table"'),
    'Brand Invitations enforces 15-per-page limit with Card/Table toggle + Search/Filter controls');
ok(str_contains($invPage['body'], 'New Invitations') && str_contains($invPage['body'], 'Kavach Audio Gear'),
    'Brand Invitations displays separated New Invitations segment and real brand records');

$ovRealCheck = DemoDataService::getCreatorOverviewData(4);
$anSumCheck = DemoDataService::getCreatorAnalyticsSummary(4);
ok(count($ovRealCheck['recent_campaigns']) <= 5 && $ovRealCheck['available_campaigns'] >= 5 && $ovRealCheck['active_collaborations'] <= 6 && $anSumCheck['completed_collaborations'] >= 1,
    'Creator Overview shows compact Recent Campaigns preview (<=5) and realistic collab counts (avail=' . $ovRealCheck['available_campaigns'] . ', active=' . $ovRealCheck['active_collaborations'] . ', completed=' . $anSumCheck['completed_collaborations'] . ')');

$discPage = httpReq("{$baseUrl}/campaigns/index.php?view=available", $creatorCookie);
ok($discPage['code'] === 200 && hasNoPhpErrors($discPage['body']), 'Discover Campaigns page renders HTTP 200 without PHP errors');
$hasAllModernBrands = true;
foreach (['Nykaa', 'Mamaearth', 'Coca-Cola', 'Myntra', 'boAt', 'brand-nykaa.svg', 'brand-mamaearth.svg', 'brand-cocacola.svg', 'brand-myntra.svg', 'brand-boat.svg', 'data-crt-sort'] as $brandMarker) {
    if (!str_contains($discPage['body'], $brandMarker)) {
        $hasAllModernBrands = false;
    }
}
ok($hasAllModernBrands, 'Discover Campaigns showcases all 5 restored modern brands (Nykaa, Mamaearth, Coca-Cola, Myntra, boAt) with SVG logos and sort selector');

// 4. Offer Accept / Decline Ownership & Duplicate Submission Guard
// Offer #3 belongs to creator #6 (PENDING invitation). Creator #4 must NOT be allowed to accept it.
$wrongOwner = DemoDataService::acceptOffer(3, 4);
ok($wrongOwner === false, 'Ownership check blocks Creator #4 from accepting Creator #6 offer');

// Create temporary campaign + pending invitation for Creator #4 to test Accept + Duplicate Guard + Cleanup
$origBrand2Bal = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = 2")['simulated_balance'] ?? 52500.0);
$tempCampAcceptId = 0;
$tempOfferAcceptId = 0;
$tempCampDeclineId = 0;
$tempOfferDeclineId = 0;
$tempDelId = 0;

try {
    Database::execute(
        "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, follower_range, deliverable_type, retention_hours, deadline, status, selected_creator_id)
         VALUES (2, 'TEMP_CRT_ACCEPT_TEST', 'Temporary verification campaign', '1 Video Review', 12000.00, 'youtube', 'Tech', '10K-100K', 'Dedicated Video', 24, DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'OFFERED', 4)"
    );
    $tempCampAcceptId = (int)Database::lastInsertId();
    Database::execute(
        "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status)
         VALUES (?, 4, 'INVITATION', 12000.00, 'Temp invite acceptance test', 'PENDING')",
        [$tempCampAcceptId]
    );
    $tempOfferAcceptId = (int)Database::lastInsertId();

    $invRefresh = httpReq("{$baseUrl}/campaigns/offers.php?tab=invitations", $creatorCookie);
    $csrf = extractCsrf($invRefresh['body']);
    $acceptRes = httpReq("{$baseUrl}/campaigns/offers.php?tab=invitations", $creatorCookie, [
        'csrf_token' => $csrf,
        'offer_id' => $tempOfferAcceptId,
        'action' => 'accept',
    ]);
    $rowAfterAccept = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [$tempOfferAcceptId]);
    $campAfterAccept = Database::fetch("SELECT status, selected_creator_id FROM campaigns WHERE id = ?", [$tempCampAcceptId]);
    ok(($rowAfterAccept['status'] ?? '') === 'ACCEPTED' && ($campAfterAccept['status'] ?? '') === 'AWAITING_PAYMENT',
        'Accept Offer button transitions invitation to ACCEPTED and campaign to AWAITING_PAYMENT');

    // Duplicate accept attempt must fail gracefully
    $dupAccept = httpReq("{$baseUrl}/campaigns/offers.php?tab=invitations", $creatorCookie, [
        'csrf_token' => $csrf,
        'offer_id' => $tempOfferAcceptId,
        'action' => 'accept',
    ]);
    ok(str_contains($dupAccept['body'], 'Unable to accept invitation'),
        'Duplicate Accept Offer submission blocked with clear error feedback');

    // Brand funds escrow so deliverable submission unlocks cleanly
    DemoDataService::fundBrandEscrow($tempCampAcceptId, 2);

    // 5. Submit Content (Deliverables) + URL Validation + Duplicate Guard
    $delPage = httpReq("{$baseUrl}/campaigns/index.php?view=my&section=deliverables", $creatorCookie);
    ok($delPage['code'] === 200 && hasNoPhpErrors($delPage['body']), 'Content & Deliverables page loads cleanly');
    ok(str_contains($delPage['body'], 'crtSubmitDeliverableModal') && str_contains($delPage['body'], 'creator_submit_deliverable'),
        'Content & Deliverables renders Submit Content modal and form');

    // Reject bad URL
    $badUrlRes = httpReq("{$baseUrl}/campaigns/index.php?view=my&section=deliverables", $creatorCookie, [
        'csrf_token' => extractCsrf($delPage['body']),
        'creator_submit_deliverable' => '1',
        'campaign_id' => $tempCampAcceptId,
        'content_url' => 'http://127.0.0.1/hack',
    ]);
    ok(str_contains($badUrlRes['body'], 'HTTPS'), 'Submit Content rejects insecure/non-allowlisted URL');

    // Submit valid HTTPS YouTube URL
    $goodUrlRes = httpReq("{$baseUrl}/campaigns/index.php?view=my&section=deliverables", $creatorCookie, [
        'csrf_token' => extractCsrf($delPage['body']),
        'creator_submit_deliverable' => '1',
        'campaign_id' => $tempCampAcceptId,
        'content_url' => 'https://www.youtube.com/watch?v=aqWaHVynmcQ',
    ]);
    $delRow = Database::fetch("SELECT id, status, content_url FROM deliverables WHERE campaign_id = ? AND creator_id = ?", [$tempCampAcceptId, 4]);
    if ($delRow) $tempDelId = (int)$delRow['id'];
    ok($delRow && str_contains($goodUrlRes['body'], 'Deliverable submitted successfully'),
        'Submit Content persists valid deliverable in MySQL deliverables table',
        $delRow ? 'row found but missing notice' : 'no deliverables row; status=' . $goodUrlRes['code']);

    // Duplicate deliverable submission blocked
    $dupDelRes = httpReq("{$baseUrl}/campaigns/index.php?view=my&section=deliverables", $creatorCookie, [
        'csrf_token' => extractCsrf($delPage['body']),
        'creator_submit_deliverable' => '1',
        'campaign_id' => $tempCampAcceptId,
        'content_url' => 'https://www.youtube.com/watch?v=aqWaHVynmcQ',
    ]);
    ok(str_contains($dupDelRes['body'], 'already submitted'),
        'Submit Content blocks duplicate deliverable submission on same campaign');

    // Test Decline Invitation flow
    Database::execute(
        "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, follower_range, deliverable_type, retention_hours, deadline, status, selected_creator_id)
         VALUES (2, 'TEMP_CRT_DECLINE_TEST', 'Temp decline campaign', '1 Reel', 9000.00, 'instagram', 'Tech', '10K-100K', 'Instagram Reel', 24, DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'OFFERED', 4)"
    );
    $tempCampDeclineId = (int)Database::lastInsertId();
    Database::execute(
        "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status)
         VALUES (?, 4, 'INVITATION', 9000.00, 'Temp invite decline test', 'PENDING')",
        [$tempCampDeclineId]
    );
    $tempOfferDeclineId = (int)Database::lastInsertId();

    $decRes = httpReq("{$baseUrl}/campaigns/offers.php?tab=invitations", $creatorCookie, [
        'csrf_token' => extractCsrf($invRefresh['body']),
        'offer_id' => $tempOfferDeclineId,
        'action' => 'reject',
    ]);
    $rowAfterDecline = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [$tempOfferDeclineId]);
    $campAfterDecline = Database::fetch("SELECT status, selected_creator_id FROM campaigns WHERE id = ?", [$tempCampDeclineId]);
    ok(($rowAfterDecline['status'] ?? '') === 'REJECTED' && ($campAfterDecline['status'] ?? '') === 'APPROVED',
        'Reject Offer updates invitation to REJECTED and restores campaign to APPROVED');
} finally {
    if ($tempDelId > 0) {
        Database::execute("DELETE FROM verification_logs WHERE deliverable_id = ?", [$tempDelId]);
        Database::execute("DELETE FROM deliverables WHERE id = ?", [$tempDelId]);
    }
    if ($tempOfferAcceptId > 0) Database::execute("DELETE FROM campaign_offers WHERE id = ?", [$tempOfferAcceptId]);
    if ($tempOfferDeclineId > 0) Database::execute("DELETE FROM campaign_offers WHERE id = ?", [$tempOfferDeclineId]);
    if ($tempCampAcceptId > 0) {
        Database::execute("UPDATE users SET simulated_balance = ? WHERE id = 2", [$origBrand2Bal]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$tempCampAcceptId]);
        Database::execute("DELETE FROM notifications WHERE link = ? OR message LIKE '%TEMP_CRT_ACCEPT_TEST%'", ["campaigns/view.php?id={$tempCampAcceptId}"]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$tempCampAcceptId]);
    }
    if ($tempCampDeclineId > 0) {
        Database::execute("DELETE FROM notifications WHERE link = ? OR message LIKE '%TEMP_CRT_DECLINE_TEST%'", ["campaigns/view.php?id={$tempCampDeclineId}"]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$tempCampDeclineId]);
    }
}

// 6. Discover Campaigns (Category/Status Filters + View Details + Apply Now + Duplicate Guard), My Collaborations, Disputes
$avail = httpReq("{$baseUrl}/campaigns/index.php?view=available", $creatorCookie);
ok($avail['code'] === 200 && hasNoPhpErrors($avail['body']) && str_contains($avail['body'], 'Discover Campaigns'),
    'Discover Campaigns renders cleanly');
ok(str_contains($avail['body'], 'data-crt-category-filter') && str_contains($avail['body'], 'data-crt-status-filter') && str_contains($avail['body'], 'crtApplyModal'),
    'Discover Campaigns includes Search, Category filter, Status filter, View Details, and Apply Now modal');
ok(str_contains($avail['body'], 'data-crt-open-apply') && str_contains($avail['body'], 'data-crt-collab-detail'),
    'Discover Campaigns buttons bind View Details and View & Apply in-page modals');

// Test live Apply Now POST + MySQL persistence + Duplicate Application guard (cleaned in finally)
$tempApplyCampId = 0;
try {
    Database::execute(
        "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, follower_range, deliverable_type, retention_hours, deadline, status, selected_creator_id)
         VALUES (2, 'TEMP_CRT_DISCOVER_APPLY', 'Temp open campaign', '1 Post', 18000.00, 'instagram', 'Tech & Gadgets', '10K-100K', 'Reel', 24, DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'APPROVED', NULL)"
    );
    $tempApplyCampId = (int)Database::lastInsertId();
    $availFresh = httpReq("{$baseUrl}/campaigns/index.php?view=available", $creatorCookie);
    $csrfApply = extractCsrf($availFresh['body']);

    // Reject budget manipulation attempt
    $tamperRes = httpReq("{$baseUrl}/campaigns/index.php?view=available", $creatorCookie, [
        'csrf_token' => $csrfApply,
        'creator_apply_campaign' => '1',
        'campaign_id' => $tempApplyCampId,
        'proposed_fee' => '99999',
        'deliverables_confirmed' => '1',
        'proposal_message' => 'Tampered budget attempt.',
    ]);
    $tamperRow = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = 4 AND offer_type = 'APPLICATION'", [$tempApplyCampId]);
    ok(!$tamperRow && str_contains($tamperRes['body'], 'cannot be modified'),
        'Backend rejects browser-submitted budget tampering');

    // Valid 3-section application uses fixed brand budget (18000.00) and saves structured creator details
    $applyRes = httpReq("{$baseUrl}/campaigns/index.php?view=available", $creatorCookie, [
        'csrf_token' => $csrfApply,
        'creator_apply_campaign' => '1',
        'campaign_id' => $tempApplyCampId,
        'instagram_url' => 'https://instagram.com/aarav_tech',
        'youtube_url' => 'https://youtube.com/@aarav_tech',
        'portfolio_url' => 'https://aaravtech.in/work',
        'follower_count' => '85K',
        'engagement_rate' => '5.4%',
        'proposal_message' => 'Clean studio creator pitch for Discover test.',
        'relevant_experience' => '12 sponsored electronics launches.',
        'deliverables_confirmed' => '1',
        'additional_message' => 'Ready within 4 days.',
    ]);
    $appRow = Database::fetch("SELECT id, offered_amount, status, message FROM campaign_offers WHERE campaign_id = ? AND creator_id = 4 AND offer_type = 'APPLICATION'", [$tempApplyCampId]);
    $parsedRow = crtParseApplicationDetails((string)($appRow['message'] ?? ''));
    ok($appRow && abs((float)$appRow['offered_amount'] - 18000.0) < 0.01 && $appRow['status'] === 'PENDING' && $parsedRow['instagram_url'] === 'https://instagram.com/aarav_tech' && str_contains($applyRes['body'], 'Application submitted successfully'),
        'Apply Now locks brand-approved campaign budget and persists structured creator proposal in MySQL');
    ok(str_contains($applyRes['body'], 'Applied – Pending') && !preg_match('/<a[^>]+href="[^"]*offers\.php\?tab=applications"[^>]*>\s*(Applied|Application)/i', $applyRes['body']),
        'Discover Campaigns renders non-clickable status badge (Applied – Pending) without redirecting');

    $dupApply = httpReq("{$baseUrl}/campaigns/index.php?view=available", $creatorCookie, [
        'csrf_token' => $csrfApply,
        'creator_apply_campaign' => '1',
        'campaign_id' => $tempApplyCampId,
        'deliverables_confirmed' => '1',
        'proposal_message' => 'Duplicate pitch',
    ]);
    ok(str_contains($dupApply['body'], 'already applied'),
        'Duplicate application to same campaign is prevented with clear message');
} finally {
    if ($tempApplyCampId > 0) {
        Database::execute("DELETE FROM notifications WHERE link LIKE ?", ["%{$tempApplyCampId}%"]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$tempApplyCampId]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$tempApplyCampId]);
    }
}

$myCollab = httpReq("{$baseUrl}/campaigns/index.php?view=my", $creatorCookie);
ok($myCollab['code'] === 200 && hasNoPhpErrors($myCollab['body']) && str_contains($myCollab['body'], 'crtCollabDetailModal'),
    'My Collaborations renders Card/Table switcher and Details modal');
$disputes = httpReq("{$baseUrl}/campaigns/index.php?view=my&section=disputes", $creatorCookie);
ok($disputes['code'] === 200 && hasNoPhpErrors($disputes['body']) && str_contains($disputes['body'], 'Creator Disputes'),
    'Creator Disputes view renders cleanly');

// 7. Earnings & Escrow Strict Scoping + My Contracts & Read-Only Escrow Lockout
$escrowRes = httpReq("{$baseUrl}/escrow.php", $creatorCookie);
ok($escrowRes['code'] === 200 && hasNoPhpErrors($escrowRes['body']), 'Creator Earnings & Escrow loads cleanly');
ok(str_contains($escrowRes['body'], 'Total Earnings') && str_contains($escrowRes['body'], 'Funds Held in Escrow') && str_contains($escrowRes['body'], 'Pending Payments') && str_contains($escrowRes['body'], 'Released Payments') && str_contains($escrowRes['body'], 'crtTxDetailModal'),
    'Creator Escrow page shows read-only earnings/held/pending/released KPIs and Transaction Details modal');
ok(!str_contains($escrowRes['body'], 'Release Escrow') && !str_contains($escrowRes['body'], 'name="action" value="release_escrow"'),
    'Creator Escrow page exposes zero release escrow authorization controls');

$contractsPage = httpReq("{$baseUrl}/contracts.php", $creatorCookie);
ok($contractsPage['code'] === 200 && hasNoPhpErrors($contractsPage['body']) && str_contains($contractsPage['body'], 'Total Contracts') && str_contains($contractsPage['body'], 'Active Contracts'),
    'My Contracts directory page loads with summary KPIs');
$creatorContracts = DemoDataService::getCreatorContracts(4);
if (!empty($creatorContracts)) {
    $sampleContractId = (int)$creatorContracts[0]['id'];
    $contractDetail = httpReq("{$baseUrl}/contracts.php?id={$sampleContractId}", $creatorCookie);
    ok($contractDetail['code'] === 200 && hasNoPhpErrors($contractDetail['body']) && str_contains($contractDetail['body'], 'Contract Terms &amp; Conditions') && !str_contains($contractDetail['body'], 'name="action" value="release_escrow"'),
        'My Contracts detail view displays complete contract record without escrow release controls');
    $contractDl = httpReq("{$baseUrl}/contracts.php?id={$sampleContractId}&download=1", $creatorCookie);
    ok($contractDl['code'] === 200 && str_contains($contractDl['body'], 'CreatorTrust Sponsorship Agreement'),
        'Download Contract endpoint returns valid contract document');
    $blockedRel = DemoDataService::releaseEscrow($sampleContractId, 4);
    ok($blockedRel === false, 'Backend DemoDataService::releaseEscrow rejects Creator actor');
    $campViewCreator = httpReq("{$baseUrl}/campaigns/view.php?id={$sampleContractId}", $creatorCookie);
    ok(!str_contains($campViewCreator['body'], 'Simulated Escrow Controls') && !str_contains($campViewCreator['body'], 'name="action" value="release_escrow"'),
        'Creator View Contract removes Simulated Escrow Controls and Release buttons');
}

$escrowScoped = DemoDataService::getCreatorEscrowData(4);
$otherCreatorLeak = array_filter($escrowScoped['transactions'], function ($tx) {
    $cid = (int)($tx['campaign_id'] ?? 0);
    $camp = Database::fetch("SELECT selected_creator_id FROM campaigns WHERE id = ?", [$cid]);
    return (int)($tx['creator_id'] ?? 0) !== 4 && (int)($camp['selected_creator_id'] ?? 0) !== 4;
});
ok(empty($otherCreatorLeak), 'Creator Escrow ledger leaks zero transactions belonging to other creators');

// 8. Notifications Filter Tabs & Mark Read + Profile Edit (with restore)
$notifPage = httpReq("{$baseUrl}/notifications.php", $creatorCookie);
ok($notifPage['code'] === 200 && hasNoPhpErrors($notifPage['body']) && str_contains($notifPage['body'], 'mark_all_read') && str_contains($notifPage['body'], 'ntype=unread'),
    'Notifications page renders filter tabs and Mark All Read cleanly');
$c4Unread = DemoDataService::getUnreadNotificationCount(4);
ok($c4Unread <= 10, "Creator unread notification count is realistic ({$c4Unread} unread)");

$origUser = Database::fetch("SELECT name, handle, platform, bio FROM users WHERE id = 4");
$profPage = httpReq("{$baseUrl}/profile.php", $creatorCookie);
ok($profPage['code'] === 200 && hasNoPhpErrors($profPage['body']) && !str_contains($profPage['body'], 'photo-1534528741775-53994a69daeb'),
    'Profile page loads with actual creator avatar');
$testBio = ($origUser['bio'] ?? '') . ' [Verified]';
$profSave = httpReq("{$baseUrl}/profile.php", $creatorCookie, [
    'csrf_token' => extractCsrf($profPage['body']),
    'name' => $origUser['name'],
    'handle' => $origUser['handle'],
    'platform' => $origUser['platform'],
    'bio' => $testBio,
]);
$savedUser = Database::fetch("SELECT bio FROM users WHERE id = 4");
ok(($savedUser['bio'] ?? '') === $testBio && str_contains($profSave['body'], 'saved successfully'),
    'Profile edit saves changes to MySQL');
Database::execute("UPDATE users SET bio = ? WHERE id = 4", [$origUser['bio']]);

// 9. Role Isolation: Brand & Admin Untouched
ok(loginAs('techpulse@brand.io', 'password123', $brandCookie), 'Brand login succeeds');
$brandDash = httpReq("{$baseUrl}/dashboard.php", $brandCookie);
ok($brandDash['code'] === 200 && !str_contains($brandDash['body'], 'creator-shell-body') && !str_contains($brandDash['body'], 'assets/css/creator.css'),
    'Brand Dashboard untouched (does not load Creator shell or CSS)');

ok(loginAs('admin@creatortrust.io', 'password123', $adminCookie), 'Admin login succeeds');
$adminDash = httpReq("{$baseUrl}/admin.php", $adminCookie);
ok($adminDash['code'] === 200 && !str_contains($adminDash['body'], 'creator-shell-body'),
    'Admin Dashboard untouched');

// 10. Sign Out terminates Creator session
$logoutRes = httpReq("{$baseUrl}/auth/logout.php", $creatorCookie);
$afterLogout = httpReq("{$baseUrl}/dashboard.php", $creatorCookie);
ok(str_contains($afterLogout['url'], 'auth/login.php'), 'Sign Out clears Creator session and protects dashboard routes');

@unlink($creatorCookie);
@unlink($brandCookie);
@unlink($adminCookie);

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
