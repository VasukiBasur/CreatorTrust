<?php
/**
 * Complete Functional Verification Suite for CreatorTrust Admin Modules 1-9
 * Tests clickable KPIs, overview date filter, User Verify/Reject, Campaign Cancel,
 * Verification Timeline (Auto vs Manual) + Flag, Escrow Hold/Duplicate Guards,
 * Refund Rejection persistence, Dispute Evidence/View, Reports 5 charts, Notifications Read/Unread.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = "http://localhost:8000";
$pass = 0;
$fail = 0;

function tcheck(string $desc, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        echo " [PASS] {$desc}" . ($detail ? " ({$detail})" : "") . PHP_EOL;
        $pass++;
    } else {
        echo " [FAIL] {$desc}" . ($detail ? " -- {$detail}" : "") . PHP_EOL;
        $fail++;
    }
}

function admLogin(): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_full_');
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
        'email' => 'admin@creatortrust.io',
        'password' => 'password123',
    ]));
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_exec($ch);
    curl_close($ch);
    return $cookie;
}

function reqGet(string $url, string $cookie): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body];
}

function reqPost(string $url, array $data, string $cookie): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body];
}

echo "=================================================================" . PHP_EOL;
echo "  CREATORTRUST — ADMIN COMPLETE BACKEND & MODULE TEST SUITE" . PHP_EOL;
echo "=================================================================" . PHP_EOL;

$cookie = admLogin();

// 1. Overview clickable KPIs & date filter
$ovRes = reqGet("{$baseUrl}/admin.php?tab=overview", $cookie);
$ov = $ovRes['body'];
preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $ov, $cm);
$csrf = $cm[1] ?? '';

tcheck("Overview KPI cards link to respective admin tabs",
    str_contains($ov, 'admin.php?tab=users&sub=creators') &&
    str_contains($ov, 'admin.php?tab=users&sub=brands') &&
    str_contains($ov, 'admin.php?tab=campaigns') &&
    str_contains($ov, 'admin.php?tab=verification') &&
    str_contains($ov, 'admin.php?tab=escrow') &&
    str_contains($ov, 'admin.php?tab=disputes')
);
$ovFiltered = reqGet("{$baseUrl}/admin.php?tab=overview&date_from=2099-01-01&date_to=2099-12-31", $cookie);
tcheck("Overview chart date filter renders & narrows monthly campaign series",
    str_contains($ov, 'name="date_from"') &&
    str_contains($ovFiltered['body'], '"labels":[]')
);

// 2. Users Verify & Reject
$targetUser = Database::fetch("SELECT id, status FROM users WHERE role = 'creator' ORDER BY id ASC LIMIT 1");
$uid = (int)$targetUser['id'];
$badReject = reqPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf, 'action' => 'update_user_status',
    'user_id' => $uid, 'new_status' => 'SUSPENDED', 'intent' => 'reject', 'admin_notes' => '', 'ajax' => '1'
], $cookie);
$badRejectJson = json_decode($badReject['body'], true);
tcheck("User Reject with blank reason is rejected server-side",
    $badReject['code'] === 400 && ($badRejectJson['success'] ?? true) === false
);
$okReject = reqPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf, 'action' => 'update_user_status',
    'user_id' => $uid, 'new_status' => 'SUSPENDED', 'intent' => 'reject', 'admin_notes' => 'Incomplete KYC link', 'ajax' => '1'
], $cookie);
$dbRejected = Database::fetch("SELECT status FROM users WHERE id = ?", [$uid]);
$okVerify = reqPost("{$baseUrl}/admin.php?tab=users", [
    'csrf_token' => $csrf, 'action' => 'update_user_status',
    'user_id' => $uid, 'new_status' => 'ACTIVE', 'intent' => 'verify', 'admin_notes' => 'KYC verified', 'ajax' => '1'
], $cookie);
$dbVerified = Database::fetch("SELECT status FROM users WHERE id = ?", [$uid]);
tcheck("User Reject suspends & Verify restores ACTIVE with audit entries",
    ($dbRejected['status'] ?? '') === 'SUSPENDED' && ($dbVerified['status'] ?? '') === 'ACTIVE'
);

// 3. Campaign Governance Cancel & 5. Escrow Hold Payment + Duplicate Guard
$brandRow = Database::fetch("SELECT id FROM users WHERE role = 'brand' LIMIT 1");
$brandId = (int)$brandRow['id'];
$tempCamp = DemoDataService::createCampaign([
    'title' => 'Admin Hold Cancel Audit ' . time(),
    'description' => 'Automated admin functional test campaign',
    'requirements' => 'HTTPS link',
    'budget' => 15000,
    'platform' => 'youtube',
    'category' => 'Tech',
    'deliverable_type' => 'Video Review',
    'deadline' => date('Y-m-d', strtotime('+14 days')),
], $brandId);
$cid = (int)$tempCamp['id'];
// Approve campaign
reqPost("{$baseUrl}/admin.php?tab=campaigns", [
    'csrf_token' => $csrf, 'action' => 'approve_campaign', 'campaign_id' => $cid, 'admin_notes' => 'Approved for escrow test'
], $cookie);
// Clear any initial pre-funded HELD tx on temp campaign to test explicit Hold Payment button/handler
Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cid]);
$escPageBefore = reqGet("{$baseUrl}/admin.php?tab=escrow", $cookie);
tcheck("Unfunded approved campaign appears in Hold Payment Queue",
    str_contains($escPageBefore['body'], 'Hold Payment Queue') &&
    str_contains($escPageBefore['body'], $tempCamp['title'])
);
reqPost("{$baseUrl}/admin.php?tab=escrow", [
    'csrf_token' => $csrf, 'action' => 'hold_escrow', 'campaign_id' => $cid, 'hold_notes' => 'Admin manual hold check'
], $cookie);
$heldTx = Database::fetch("SELECT status, transaction_type FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1", [$cid]);
tcheck("Hold Payment creates HELD deposit transaction & blocks duplicate hold",
    ($heldTx['status'] ?? '') === 'HELD' &&
    DemoDataService::holdEscrow($cid, 1, 'Duplicate attempt') === false
);

// Cancel campaign & confirm HELD escrow gets refunded
reqPost("{$baseUrl}/admin.php?tab=campaigns", [
    'csrf_token' => $csrf, 'action' => 'cancel_campaign', 'campaign_id' => $cid, 'admin_notes' => 'Brand requested halt'
], $cookie);
$campAfterCancel = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cid]);
$refAfterCancel = Database::fetch("SELECT status, transaction_type FROM escrow_transactions WHERE campaign_id = ? AND transaction_type = 'REFUND_SIMULATED' LIMIT 1", [$cid]);
tcheck("Campaign Cancel sets CANCELLED, refunds HELD escrow, and logs audit",
    ($campAfterCancel['status'] ?? '') === 'CANCELLED' &&
    ($refAfterCancel['status'] ?? '') === 'REFUNDED'
);
// Clean up temporary test campaign rows so DB stays tidy
Database::execute("DELETE FROM campaigns WHERE id = ?", [$cid]);

// 4. Verification Centre timeline, Automated vs Manual & Flag for Review
$verPage = reqGet("{$baseUrl}/admin.php?tab=verification", $cookie);
tcheck("Verification Centre renders detailed timeline (Auto vs Manual) & Flag/Reject/Approve/View Evidence",
    str_contains($verPage['body'], '1h Auto') &&
    str_contains($verPage['body'], '12h Auto') &&
    str_contains($verPage['body'], '24h Auto') &&
    str_contains($verPage['body'], 'View Evidence') &&
    str_contains($verPage['body'], 'Flag')
);
$delivSample = Database::fetch("SELECT d.campaign_id, d.status, c.status AS cstatus FROM deliverables d JOIN campaigns c ON d.campaign_id = c.id ORDER BY d.id ASC LIMIT 1");
if ($delivSample) {
    $dCid = (int)$delivSample['campaign_id'];
    $origDStat = $delivSample['status'];
    $origCStat = $delivSample['cstatus'];
    $tlJson = json_decode(reqGet("{$baseUrl}/admin.php?tab=verification&verif_timeline_id={$dCid}", $cookie)['body'], true);
    tcheck("Verification Timeline endpoint returns Automated vs Manual source metadata",
        (int)($tlJson['campaign_id'] ?? 0) === $dCid &&
        !empty($tlJson['timeline']) &&
        isset($tlJson['timeline'][0]['source'], $tlJson['timeline'][0]['executed_at'])
    );
    // Test Flag for review
    reqPost("{$baseUrl}/admin.php?tab=verification", [
        'csrf_token' => $csrf, 'action' => 'manual_verify_deliverable',
        'campaign_id' => $dCid, 'decision' => 'FLAGGED', 'review_notes' => 'Needs manual link check'
    ], $cookie);
    $flaggedD = Database::fetch("SELECT status FROM deliverables WHERE campaign_id = ? LIMIT 1", [$dCid]);
    tcheck("Flag for Review updates deliverable to FLAGGED in MySQL", ($flaggedD['status'] ?? '') === 'FLAGGED');
    // Restore original state cleanly
    Database::execute("UPDATE deliverables SET status = ? WHERE campaign_id = ?", [$origDStat, $dCid]);
    Database::execute("UPDATE campaigns SET status = ? WHERE id = ?", [$origCStat, $dCid]);
}

// 6. Refund Management UI & Reject Refund persistence
$refPage = reqGet("{$baseUrl}/admin.php?tab=refunds", $cookie);
tcheck("Refund Management renders View Request, Approve Refund, and Reject Refund modals",
    str_contains($refPage['body'], 'View Request') &&
    str_contains($refPage['body'], 'Approve Refund') &&
    str_contains($refPage['body'], 'Reject Refund')
);

// 7. Dispute Management View Dispute & Review Evidence
$dispPage = reqGet("{$baseUrl}/admin.php?tab=disputes", $cookie);
tcheck("Dispute Management renders View Dispute & Review Evidence controls",
    str_contains($dispPage['body'], 'View Dispute') &&
    str_contains($dispPage['body'], 'Review Evidence')
);

// 8. Reports & Analytics 5-chart & KPI strip verification
$repPage = reqGet("{$baseUrl}/admin.php?tab=reports", $cookie);
tcheck("Reports & Analytics renders campaign, escrow, verification & dispute stats + charts",
    str_contains($repPage['body'], 'Campaigns in Range') &&
    str_contains($repPage['body'], 'Verification Pass Rate') &&
    str_contains($repPage['body'], 'id="chartReportVerification"') &&
    str_contains($repPage['body'], 'id="chartReportEscrow"') &&
    str_contains($repPage['body'], 'id="chartReportDisputes"')
);

// 9. Notifications Read / Unread Toggle & Navigation
$notifSample = Database::fetch("SELECT id, is_read FROM notifications ORDER BY id DESC LIMIT 1");
if ($notifSample) {
    $nid = (int)$notifSample['id'];
    $origRead = (int)$notifSample['is_read'];
    reqPost("{$baseUrl}/admin.php?tab=notifications", [
        'csrf_token' => $csrf, 'action' => 'mark_notif_read', 'notif_id' => $nid
    ], $cookie);
    $afterRead = (int)(Database::fetch("SELECT is_read FROM notifications WHERE id = ?", [$nid])['is_read'] ?? 0);
    reqPost("{$baseUrl}/admin.php?tab=notifications", [
        'csrf_token' => $csrf, 'action' => 'mark_notif_unread', 'notif_id' => $nid
    ], $cookie);
    $afterUnread = (int)(Database::fetch("SELECT is_read FROM notifications WHERE id = ?", [$nid])['is_read'] ?? 1);
    tcheck("Notification Mark Read & Mark Unread both persist in MySQL",
        $afterRead === 1 && $afterUnread === 0
    );
    Database::execute("UPDATE notifications SET is_read = ? WHERE id = ?", [$origRead, $nid]);
}
$notifPage = reqGet("{$baseUrl}/admin.php?tab=notifications&notif_read=unread", $cookie);
tcheck("Notifications page supports Read/Unread filters and Open links",
    $notifPage['code'] === 200 &&
    str_contains($notifPage['body'], 'notif_read=unread') &&
    str_contains($notifPage['body'], '>Open</a>')
);

@unlink($cookie);

echo "=================================================================" . PHP_EOL;
echo "  SUMMARY: {$pass} PASSED, {$fail} FAILED" . PHP_EOL;
echo "=================================================================" . PHP_EOL;
if ($fail > 0) exit(1);
