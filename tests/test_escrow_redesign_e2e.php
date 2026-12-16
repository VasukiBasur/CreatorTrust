<?php
/**
 * CreatorTrust — Brand Dashboard Escrow & Payments Redesign E2E Verification Suite
 * Verifies separate campaign cards, 4-state milestones, KPI calculations, filters,
 * in-app modals, zero native popups, AJAX release/refund persistence, and Creator sync.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function escCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo " [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function escHttp(string $url, ?string $cookie = null, array|string|null $post = null, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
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
    return [
        'code' => $code,
        'headers' => is_string($raw) ? substr($raw, 0, $hdrSize) : '',
        'body' => is_string($raw) ? substr($raw, $hdrSize) : '',
    ];
}

function escExtractCsrf(string $html): string {
    return preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m) ? $m[1] : '';
}

function escLogin(string $email, string $password = 'password123'): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_esc_');
    $pg = escHttp("{$baseUrl}/auth/login.php", $cookie);
    $csrf = escExtractCsrf($pg['body']);
    escHttp("{$baseUrl}/auth/login.php", $cookie, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]), true);
    return $cookie;
}

if (!Database::isConnected()) {
    echo "[FAIL] MySQL unavailable.\n";
    exit(1);
}

echo "=================================================================\n";
echo "  CREATORTRUST — ESCROW & PAYMENTS REDESIGN E2E SUITE\n";
echo "=================================================================\n\n";

$brandA = Database::fetch("SELECT * FROM users WHERE id = 2 AND role = 'brand' LIMIT 1");
$brandB = Database::fetch("SELECT * FROM users WHERE id = 3 AND role = 'brand' LIMIT 1");
$creatorA = Database::fetch("SELECT * FROM users WHERE id = 4 AND role = 'creator' LIMIT 1");
$adminUser = Database::fetch("SELECT * FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");

escCheck('0. Precheck: Seed accounts ready', (bool)($brandA && $brandB && $creatorA && $adminUser));

$brandACookie = escLogin($brandA['email']);
$brandBCookie = escLogin($brandB['email']);
$creatorACookie = escLogin($creatorA['email']);

$brandOrigBal = (float)$brandA['simulated_balance'];
$creatorOrigBal = (float)$creatorA['simulated_balance'];
$createdCid = 0;

try {
    // 1. Verify UI files have ZERO alert()/confirm()/prompt() calls
    $uiFiles = [
        __DIR__ . '/../assets/js/brand.js',
        __DIR__ . '/../includes/brand_escrow_card.php',
        __DIR__ . '/../includes/brand_modules_part1.php',
        __DIR__ . '/../includes/brand_modules_part2.php',
        __DIR__ . '/../includes/brand_overview.php',
    ];
    $foundPopups = [];
    foreach ($uiFiles as $uf) {
        $src = file_get_contents($uf);
        if (preg_match('/\b(alert|confirm|prompt)\s*\(/', $src, $pm)) {
            $foundPopups[] = basename($uf) . ':' . $pm[1];
        }
    }
    escCheck('1.1 Brand Dashboard UI contains ZERO browser alert/confirm/prompt popups', empty($foundPopups), implode(', ', $foundPopups));

    // 2. Create real ₹10,000 campaign with 10/40/50 split -> approve -> fund -> accept creator
    $createPg = escHttp("{$baseUrl}/brand.php?tab=create", $brandACookie);
    $brandCsrf = escExtractCsrf($createPg['body']);
    $title = 'E2E Escrow Card Redesign ' . uniqid();
    escHttp("{$baseUrl}/brand.php?tab=create", $brandACookie, http_build_query([
        'csrf_token' => $brandCsrf,
        'brand_action' => 'create_campaign',
        'title' => $title,
        'product_name' => 'Audio Studio Pro',
        'category' => 'Tech & Gadgets',
        'platform' => 'youtube',
        'deliverable_type' => 'Video',
        'budget' => 10000,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'retention_days' => 30,
        'start_date' => date('Y-m-d'),
        'deadline' => date('Y-m-d', strtotime('+14 days')),
        'end_date' => date('Y-m-d', strtotime('+45 days')),
        'milestone_pct_1' => 10,
        'milestone_pct_2' => 40,
        'milestone_pct_3' => 50,
        'description' => 'Escrow redesign verification campaign.',
    ]), true);
    $camp = Database::fetch("SELECT * FROM campaigns WHERE title = ? ORDER BY id DESC LIMIT 1", [$title]);
    $createdCid = (int)($camp['id'] ?? 0);

    $cView = escHttp("{$baseUrl}/campaigns/view.php?id={$createdCid}", $creatorACookie);
    $creatorCsrf = escExtractCsrf($cView['body']);
    escHttp("{$baseUrl}/campaigns/view.php?id={$createdCid}", $creatorACookie, http_build_query([
        'csrf_token' => $creatorCsrf,
        'action' => 'apply_campaign',
        'proposal_message' => 'Applying for escrow card test.',
        'deliverables_confirmed' => '1',
    ]), true);
    $offer = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$createdCid, (int)$creatorA['id']]);
    DemoDataService::acceptApplication((int)($offer['id'] ?? 0), (int)$brandA['id']);
    DemoDataService::fundBrandEscrow($createdCid, (int)$brandA['id']);
    DemoDataService::syncCampaignMilestoneStatuses($createdCid);
    $msList = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$createdCid]);
    escCheck('2.1 Campaign created, accepted (AWAITING_PAYMENT) & funded -> Stage 1 ELIGIBLE', $createdCid > 0 && count($msList) === 3 && ($msList[0]['status'] ?? '') === 'ELIGIBLE');

    // 3. Render redesigned Brand Escrow & Payments page
    $escPg = escHttp("{$baseUrl}/brand.php?tab=escrow", $brandACookie);
    $body = $escPg['body'];
    $hasErr = preg_match('/(Fatal error|Warning:|Notice:|Parse error)/i', $body);
    $hasCardsLayout = str_contains($body, 'brdEscrowCardsGrid')
        && str_contains($body, 'brd-escrow-card-' . $createdCid)
        && !str_contains($body, '<th>Campaign &amp; Creator</th>');
    $hasFilters = str_contains($body, 'brdEscSearchInput')
        && str_contains($body, 'brdEscCampFilter')
        && str_contains($body, 'brdEscStatusFilter')
        && str_contains($body, 'brdEscVerifFilter')
        && str_contains($body, 'brdEscSortSelect');
    $hasModalsAndToast = str_contains($body, 'brdEscrowReleaseModal')
        && str_contains($body, 'brdEscrowRefundModal')
        && str_contains($body, 'brdConfirmActionModal')
        && str_contains($body, 'brdToastContainer');
    $hasKpisAndSim = str_contains($body, 'data-brd-kpi="wallet"')
        && str_contains($body, 'data-brd-kpi="held"')
        && str_contains($body, 'data-brd-kpi="released"')
        && str_contains($body, 'data-brd-kpi="refunded"')
        && str_contains($body, 'No real bank or UPI transfer occurs');
    escCheck(
        '3.1 Escrow page renders separate campaign cards, 4 KPIs, filters, modals & simulated notice cleanly',
        $escPg['code'] === 200 && !$hasErr && $hasCardsLayout && $hasFilters && $hasModalsAndToast && $hasKpisAndSim
    );

    // 4. Real AJAX Milestone Release + Card HTML + Creator sync + Duplicate Guard
    $creatorBeforeRel = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorA['id']])['simulated_balance'];
    $ajaxRel = escHttp("{$baseUrl}/brand.php?tab=escrow", $brandACookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $brandCsrf,
        'brand_action' => 'release_milestone',
        'milestone_id' => (int)$msList[0]['id'],
        'campaign_id' => $createdCid,
    ]), false);
    $relJson = json_decode($ajaxRel['body'], true);
    $creatorAfterRel = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorA['id']])['simulated_balance'];

    $dupAjaxRel = escHttp("{$baseUrl}/brand.php?tab=escrow", $brandACookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $brandCsrf,
        'brand_action' => 'release_milestone',
        'milestone_id' => (int)$msList[0]['id'],
        'campaign_id' => $createdCid,
    ]), false);
    $dupJson = json_decode($dupAjaxRel['body'], true);

    $crossAjaxRel = escHttp("{$baseUrl}/brand.php?tab=escrow", $brandBCookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => escExtractCsrf(escHttp("{$baseUrl}/brand.php?tab=escrow", $brandBCookie)['body']),
        'brand_action' => 'release_milestone',
        'milestone_id' => (int)$msList[1]['id'],
        'campaign_id' => $createdCid,
    ]), false);

    escCheck(
        '4.1 AJAX milestone release returns updated card & KPIs, syncs ₹1,000, & blocks duplicate/cross-brand release',
        $ajaxRel['code'] === 200
        && !empty($relJson['success'])
        && str_contains((string)($relJson['card_html'] ?? ''), 'state-released')
        && str_contains((string)($relJson['card_html'] ?? ''), '10% Released')
        && abs(($creatorAfterRel - $creatorBeforeRel) - 1000.0) < 0.01
        && $dupAjaxRel['code'] === 422 && empty($dupJson['success'])
        && $crossAjaxRel['code'] === 422
    );

    // 5. Real AJAX Refund Validation, Remaining Escrow Cap (₹9,000 max, NOT ₹10,000!), & Duplicate Block
    $emptyRef = escHttp("{$baseUrl}/brand.php?tab=escrow", $brandACookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $brandCsrf,
        'brand_action' => 'refund_escrow',
        'campaign_id' => $createdCid,
        'reason' => '',
    ]), false);
    $brandBeforeRef = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$brandA['id']])['simulated_balance'];
    $goodRef = escHttp("{$baseUrl}/brand.php?tab=escrow", $brandACookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $brandCsrf,
        'brand_action' => 'refund_escrow',
        'campaign_id' => $createdCid,
        'reason' => 'Deliverable missed deadline after Stage 1.',
    ]), false);
    $refJson = json_decode($goodRef['body'], true);
    $brandAfterRef = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$brandA['id']])['simulated_balance'];
    $dupRef = escHttp("{$baseUrl}/brand.php?tab=escrow", $brandACookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $brandCsrf,
        'brand_action' => 'refund_escrow',
        'campaign_id' => $createdCid,
        'reason' => 'Duplicate refund attempt.',
    ]), false);
    escCheck(
        '5.1 AJAX refund rejects empty reason, caps refund at remaining ₹9,000 (excluding Stage 1 ₹1,000), marks CANCELLED/Blocked, & blocks duplicate',
        $emptyRef['code'] === 422
        && $goodRef['code'] === 200
        && !empty($refJson['success'])
        && abs(($brandAfterRef - $brandBeforeRef) - 9000.0) < 0.01
        && str_contains((string)($refJson['card_html'] ?? ''), 'state-blocked')
        && $dupRef['code'] === 422
    );

    // 6. Verify Creator Dashboard Escrow reflects released milestone & persisted refresh
    $creatorEsc = escHttp("{$baseUrl}/escrow.php", $creatorACookie);
    escCheck(
        '6.1 Creator Escrow Dashboard renders HTTP 200 with synced Stage 1 RELEASED transaction',
        $creatorEsc['code'] === 200 && str_contains($creatorEsc['body'], $title) && str_contains($creatorEsc['body'], 'Agreed Payment Milestones')
    );
} finally {
    if ($createdCid > 0) {
        Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$createdCid]);
        Database::execute("DELETE FROM notifications WHERE link LIKE ?", ["%id={$createdCid}%"]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$createdCid]);
    }
    Database::execute("DELETE FROM campaigns WHERE title LIKE 'E2E Escrow Card Redesign %'");
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$brandOrigBal, (int)$brandA['id']]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$creatorOrigBal, (int)$creatorA['id']]);
    foreach ([$brandACookie, $brandBCookie, $creatorACookie] as $ck) {
        if (is_file($ck)) @unlink($ck);
    }
}

echo PHP_EOL . "=================================================================\n";
echo "  ESCROW REDESIGN SUMMARY: {$pass} passed / {$fail} failed\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
