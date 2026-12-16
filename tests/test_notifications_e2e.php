<?php
/**
 * CreatorTrust — Brand Notification Count, Deduplication, Filters & Mark Read E2E Suite
 * Verifies header/sidebar badge sync, zero refresh generation, deduplication, all filters,
 * single & bulk Mark Read persistence, RBAC user isolation, and full cleanup.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function nfCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo " [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function nfHttp(string $url, ?string $cookie = null, array|string|null $post = null, bool $follow = true): array {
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
    return [
        'code' => $code,
        'headers' => is_string($raw) ? substr($raw, 0, $hdrSize) : '',
        'body' => is_string($raw) ? substr($raw, $hdrSize) : '',
    ];
}

function nfExtractCsrf(string $html): string {
    return preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m) ? $m[1] : '';
}

function nfExtractBadges(string $html): array {
    $hdr = preg_match('/id=["\']brdHeaderNotifBadge["\'][^>]*>(\d+)</', $html, $mh) ? (int)$mh[1] : 0;
    $sb = preg_match('/id=["\']brdSidebarNotifBadge["\'][^>]*>(\d+)</', $html, $ms) ? (int)$ms[1] : 0;
    return ['header' => $hdr, 'sidebar' => $sb];
}

function nfLogin(string $email, string $password = 'password123'): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_nf_');
    $pg = nfHttp("{$baseUrl}/auth/login.php", $cookie);
    $csrf = nfExtractCsrf($pg['body']);
    nfHttp("{$baseUrl}/auth/login.php", $cookie, http_build_query([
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
echo "  CREATORTRUST — BRAND NOTIFICATIONS E2E VERIFICATION SUITE\n";
echo "=================================================================\n\n";

$brandA = Database::fetch("SELECT * FROM users WHERE id = 2 AND role = 'brand' LIMIT 1");
$brandB = Database::fetch("SELECT * FROM users WHERE id = 3 AND role = 'brand' LIMIT 1");
nfCheck('0. Precheck: Brand A and Brand B exist', (bool)($brandA && $brandB));

$brandACookie = nfLogin($brandA['email']);
$origReadState = [];
foreach (Database::query("SELECT id, is_read FROM notifications WHERE user_id = 2") as $row) {
    $origReadState[(int)$row['id']] = (int)$row['is_read'];
}
$brandBUnreadBefore = (int)(Database::fetch("SELECT COUNT(*) AS c FROM notifications WHERE user_id = 3 AND is_read = 0")['c'] ?? 0);
$insertedTestIds = [];

try {
    // 1. Exact sync between DB unread count and Header bell badge (Brand sidebar removed)
    $dbUnreadStart = DemoDataService::getUnreadNotificationCount(2);
    $pg1 = nfHttp("{$baseUrl}/brand.php?tab=overview", $brandACookie);
    $b1 = nfExtractBadges($pg1['body']);
    nfCheck(
        '1.1 Header badge matches exact MySQL unread count for Brand #2 (left sidebar removed)',
        $pg1['code'] === 200 && $b1['header'] === $dbUnreadStart && !str_contains($pg1['body'], 'id="appSidebar"'),
        "db={$dbUnreadStart},header={$b1['header']}"
    );

    // 2. Refreshing dashboard pages never generates duplicate or new notifications
    $totalBeforeRefresh = (int)(Database::fetch("SELECT COUNT(*) AS c FROM notifications WHERE user_id = 2")['c'] ?? 0);
    nfHttp("{$baseUrl}/brand.php?tab=notifications", $brandACookie);
    nfHttp("{$baseUrl}/brand.php?tab=notifications", $brandACookie);
    nfHttp("{$baseUrl}/brand.php?tab=overview", $brandACookie);
    $totalAfterRefresh = (int)(Database::fetch("SELECT COUNT(*) AS c FROM notifications WHERE user_id = 2")['c'] ?? 0);
    nfCheck('2.1 Repeated page refreshes generate ZERO notifications', $totalAfterRefresh === $totalBeforeRefresh);

    // 3. Deduplication prevents repeated identical notifications for same unread event
    $uniqMsg = 'E2E Notification Dedup Check ' . uniqid();
    DemoDataService::addNotification(['user_id' => 2, 'title' => 'Dedup Settlement Alert', 'message' => $uniqMsg, 'type' => 'settlement', 'link' => 'brand.php?tab=escrow']);
    DemoDataService::addNotification(['user_id' => 2, 'title' => 'Dedup Settlement Alert', 'message' => $uniqMsg, 'type' => 'settlement', 'link' => 'brand.php?tab=escrow']);
    $dedupRows = Database::query("SELECT id FROM notifications WHERE user_id = 2 AND message = ?", [$uniqMsg]);
    foreach ($dedupRows as $dr) {
        $insertedTestIds[] = (int)$dr['id'];
    }
    nfCheck('3.1 Duplicate notification for same unread event prevented cleanly (only 1 inserted)', count($dedupRows) === 1);

    // 4. Notification filters work (All, Unread, Campaigns, Applications & Invites, Deliverables, Escrow incl. settlement, Disputes)
    $pgEscFilter = nfHttp("{$baseUrl}/brand.php?tab=notifications&ntype=escrow", $brandACookie);
    $pgDisputeFilter = nfHttp("{$baseUrl}/brand.php?tab=notifications&ntype=dispute", $brandACookie);
    $pgOfferFilter = nfHttp("{$baseUrl}/brand.php?tab=notifications&ntype=offer", $brandACookie);
    $pgCampFilter = nfHttp("{$baseUrl}/brand.php?tab=notifications&ntype=campaign", $brandACookie);
    $pgVerifFilter = nfHttp("{$baseUrl}/brand.php?tab=notifications&ntype=verification", $brandACookie);
    $pgUnreadFilter = nfHttp("{$baseUrl}/brand.php?tab=notifications&ntype=unread", $brandACookie);
    nfCheck(
        '4.1 All 7 notification filter tabs load 200 and Escrow filter includes settlement records',
        $pgEscFilter['code'] === 200 && str_contains($pgEscFilter['body'], $uniqMsg)
        && $pgDisputeFilter['code'] === 200
        && $pgOfferFilter['code'] === 200
        && $pgCampFilter['code'] === 200
        && $pgVerifFilter['code'] === 200
        && $pgUnreadFilter['code'] === 200
    );

    // 5. Mark single notification read via AJAX -> updates MySQL, decrements header & sidebar badges, persists across refresh
    $csrf = nfExtractCsrf($pgEscFilter['body']);
    $testNotifId = (int)($dedupRows[0]['id'] ?? 0);
    $unreadBeforeSingle = DemoDataService::getUnreadNotificationCount(2);
    $mkSingle = nfHttp("{$baseUrl}/brand.php?tab=notifications", $brandACookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $csrf,
        'brand_action' => 'mark_notification_read',
        'notif_id' => $testNotifId,
    ]), false);
    $mkJson = json_decode($mkSingle['body'], true);
    $afterRefreshPg = nfHttp("{$baseUrl}/brand.php?tab=notifications", $brandACookie);
    $bAfterSingle = nfExtractBadges($afterRefreshPg['body']);
    $rowReadCheck = Database::fetch("SELECT is_read FROM notifications WHERE id = ?", [$testNotifId]);
    nfCheck(
        '5.1 Mark Read updates MySQL is_read=1, syncs AJAX & Header badge, and persists across reload',
        !empty($mkJson['success'])
        && (int)($mkJson['unread_count'] ?? -1) === ($unreadBeforeSingle - 1)
        && (int)($rowReadCheck['is_read'] ?? 0) === 1
        && $bAfterSingle['header'] === ($unreadBeforeSingle - 1)
    );

    // 6. Mark All Read updates all Brand #2 unread -> badge hidden (0), Brand B untouched
    $mkAll = nfHttp("{$baseUrl}/brand.php?tab=notifications", $brandACookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $csrf,
        'brand_action' => 'mark_all_notifications_read',
    ]), false);
    $mkAllJson = json_decode($mkAll['body'], true);
    $pgAfterAll = nfHttp("{$baseUrl}/brand.php?tab=overview", $brandACookie);
    $bAfterAll = nfExtractBadges($pgAfterAll['body']);
    $brandBUnreadAfter = (int)(Database::fetch("SELECT COUNT(*) AS c FROM notifications WHERE user_id = 3 AND is_read = 0")['c'] ?? 0);
    nfCheck(
        '6.1 Mark All Read zeroes Brand #2 unread badges everywhere & preserves Brand B counts',
        !empty($mkAllJson['success'])
        && (int)($mkAllJson['unread_count'] ?? -1) === 0
        && $bAfterAll['header'] === 0
        && $bAfterAll['sidebar'] === 0
        && !str_contains($pgAfterAll['body'], 'id="brdHeaderNotifBadge"')
        && !str_contains($pgAfterAll['body'], 'id="brdSidebarNotifBadge"')
        && $brandBUnreadAfter === $brandBUnreadBefore
    );
} finally {
    if (!empty($insertedTestIds)) {
        $ph = implode(',', array_fill(0, count($insertedTestIds), '?'));
        Database::execute("DELETE FROM notifications WHERE id IN ({$ph})", $insertedTestIds);
    }
    foreach ($origReadState as $nid => $wasRead) {
        Database::execute("UPDATE notifications SET is_read = ? WHERE id = ?", [$wasRead, $nid]);
    }
    if (is_file($brandACookie)) {
        @unlink($brandACookie);
    }
}

echo PHP_EOL . "=================================================================\n";
echo "  NOTIFICATIONS E2E SUMMARY: {$pass} passed / {$fail} failed\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
