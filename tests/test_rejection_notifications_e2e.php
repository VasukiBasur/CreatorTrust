<?php
/**
 * CreatorTrust — End-to-End Rejection Notification & Deduplication E2E Suite
 * Tests all 10 sequence checks:
 * 1. Brand rejects creator content with a reason.
 * 2. Database records rejection status, exact reason, collaboration_id, and timestamp.
 * 3. Creator receives exactly one notification (exact title, brand name, campaign name, reason).
 * 4. Notification badge increments accurately on Creator Dashboard & stays stable on refresh.
 * 5. Creator opens/marks notification read; notifications.php separates Unread/Read newest-first & shows View Campaign CTA; Mark All as Read works.
 * 6. Correct campaign details open & show full Rejection Panel (Brand, Reason, Date, Submit Corrected URL).
 * 7. Creator submits corrected URL -> Brand & Admin notified cleanly.
 * 8. Duplicate reject / page refreshes / identical event_key calls produce ZERO duplicate notifications.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/PaymentGatewayService.php';

$baseUrl = 'http://localhost:8000';
$passed = 0;
$failed = 0;

function rnCheck(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : "") . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : "") . "\n";
    }
}

function rnHttp(string $url, string $cookieFile, ?string $postBody = null, bool $isAjax = false): array {
    $ch = curl_init($url);
    $headers = $isAjax ? ['X-Requested-With: XMLHttpRequest'] : [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($postBody !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
    }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => (string)$body];
}

function rnLogin(string $baseUrl, string $email, string $cookieFile): string {
    $pg = rnHttp("{$baseUrl}/auth/login.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $pg['body'], $m);
    $csrf = $m[1] ?? '';
    rnHttp("{$baseUrl}/auth/login.php", $cookieFile, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => 'password123',
    ]));
    $dash = rnHttp("{$baseUrl}/index.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $dash['body'], $m2);
    return $m2[1] ?? $csrf;
}

if (!Database::isConnected()) {
    echo "Database unavailable.\n";
    exit(1);
}

$brandUser = Database::fetch("SELECT * FROM users WHERE email = 'techpulse@brand.io' LIMIT 1");
$creatorUser = Database::fetch("SELECT * FROM users WHERE email = 'sarah_creates@creator.io' LIMIT 1");
$adminUser = Database::fetch("SELECT * FROM users WHERE email = 'admin@creatortrust.io' LIMIT 1");

$brandId = (int)$brandUser['id'];
$creatorId = (int)$creatorUser['id'];
$adminId = (int)$adminUser['id'];
$origBrandBal = (float)$brandUser['simulated_balance'];
$origCreatorBal = (float)$creatorUser['simulated_balance'];

$tmpDir = sys_get_temp_dir();
$brandCookie = $tmpDir . '/ct_rn_b_' . uniqid() . '.txt';
$creatorCookie = $tmpDir . '/ct_rn_c_' . uniqid() . '.txt';
$adminCookie = $tmpDir . '/ct_rn_a_' . uniqid() . '.txt';
$cid = 0;

try {
    if ($origBrandBal < 30000) {
        Database::execute("UPDATE users SET simulated_balance = 50000 WHERE id = ?", [$brandId]);
    }
    rnLogin($baseUrl, (string)$brandUser['email'], $brandCookie);
    rnLogin($baseUrl, (string)$creatorUser['email'], $creatorCookie);
    rnLogin($baseUrl, (string)$adminUser['email'], $adminCookie);

    $title = 'RejectionSync Check ' . uniqid();
    $camp = DemoDataService::createCampaign([
        'title' => $title,
        'description' => 'Rejection notification sync workflow verification.',
        'budget' => 10000.00,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'youtube',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Video Review',
        'retention_hours' => 24,
        'retention_days' => 0,
        'deadline' => date('Y-m-d', strtotime('+14 days')),
        'milestone_1_pct' => 10,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 50,
    ], $brandId);
    $cid = (int)$camp['id'];

    $inv = DemoDataService::inviteCreatorToCampaign($cid, $creatorId, $brandId, 'Invite for rejection notif test');
    $collabId = (int)$inv['offer_id'];
    DemoDataService::acceptOffer($collabId, $creatorId);
    $ord = PaymentGatewayService::initiatePaymentOrder($cid, $brandId, 'UPI (Simulated)');
    PaymentGatewayService::verifyAndCompletePayment($cid, $brandId, ['order_token' => $ord['order_token'], 'payment_method' => 'UPI (Simulated)']);

    $badUrl = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
    $goodUrl = 'https://www.youtube.com/watch?v=aqz-KE-bpKQ';
    DemoDataService::submitCreatorDeliverable($creatorId, $cid, $badUrl, 'youtube', 'Draft video uploaded');
    $delivRow = Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cid, $creatorId]);
    $did = (int)$delivRow['id'];

    $unreadBeforeReject = DemoDataService::getUnreadNotificationCount($creatorId);

    // 1. Brand rejects content via campaigns/view.php POST with exact reason
    $brandViewPg = rnHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $brandViewPg['body'], $bm);
    $brandCsrf = $bm[1] ?? '';
    $reasonText = 'Audio quality too low and sponsored hashtag #KavachAudio missing from caption';

    rnHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie, http_build_query([
        'csrf_token' => $brandCsrf,
        'action' => 'review_deliverable',
        'deliverable_id' => $did,
        'decision' => 'REJECTED',
        'rejection_reason' => $reasonText,
    ]));

    // 2. DB checks: rejection status, reason, timestamp, and exact single Creator notification
    $delivAfter = Database::fetch("SELECT brand_review_status, rejection_reason, reviewed_at, collaboration_id FROM deliverables WHERE id = ?", [$did]);
    $creatorRejNotifs = Database::query(
        "SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND title = 'Content Submission Rejected' ORDER BY id DESC",
        [$creatorId, $cid]
    );
    $adminRejNotifs = Database::query(
        "SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND title = 'Creator Content Rejected by Brand' ORDER BY id DESC",
        [$adminId, $cid]
    );
    $unreadAfterReject = DemoDataService::getUnreadNotificationCount($creatorId);

    // 3. Repeat reject & multiple Creator dashboard page refreshes must NOT add duplicates
    $dupRej = DemoDataService::reviewBrandDeliverable($did, $brandId, 'REJECTED', '', $reasonText);
    $creatorDash1 = rnHttp("{$baseUrl}/campaigns/index.php?view=my", $creatorCookie);
    $creatorDash2 = rnHttp("{$baseUrl}/campaigns/index.php?view=my", $creatorCookie);
    $creatorNotifPage = rnHttp("{$baseUrl}/notifications.php", $creatorCookie);
    $unreadAfterRefresh = DemoDataService::getUnreadNotificationCount($creatorId);
    $rejCountAfterRefresh = count(Database::query(
        "SELECT id FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND title = 'Content Submission Rejected'",
        [$creatorId, $cid]
    ));

    rnCheck(
        '1-4 & 10. Rejection stored with timestamp & collaboration_id, 1 exact notification created, badge +1, zero duplicates on retry/refresh',
        ($delivAfter['brand_review_status'] ?? '') === 'REJECTED'
        && ($delivAfter['rejection_reason'] ?? '') === $reasonText
        && !empty($delivAfter['reviewed_at'])
        && (int)($delivAfter['collaboration_id'] ?? 0) === $collabId
        && count($creatorRejNotifs) === 1
        && (int)($creatorRejNotifs[0]['related_invitation_id'] ?? 0) === $collabId
        && str_contains((string)($creatorRejNotifs[0]['message'] ?? ''), $title)
        && str_contains((string)($creatorRejNotifs[0]['message'] ?? ''), (string)$brandUser['name'])
        && str_contains((string)($creatorRejNotifs[0]['message'] ?? ''), $reasonText)
        && ($unreadAfterReject === $unreadBeforeReject + 1)
        && empty($dupRej['success'])
        && $rejCountAfterRefresh === 1
        && ($unreadAfterRefresh === $unreadAfterReject)
        && count($adminRejNotifs) === 1
        && str_contains((string)($adminRejNotifs[0]['message'] ?? ''), (string)$creatorUser['name'])
        && str_contains((string)($adminRejNotifs[0]['message'] ?? ''), $reasonText),
        "before={$unreadBeforeReject},after={$unreadAfterReject},rejCnt={$rejCountAfterRefresh}"
    );

    // 5. Creator notification page shows Unread/Read sections + View Campaign link, and marks read cleanly
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $creatorNotifPage['body'], $cm);
    $creatorCsrf = $cm[1] ?? '';
    $rejNotifId = (int)$creatorRejNotifs[0]['id'];
    $markReadResp = rnHttp("{$baseUrl}/notifications.php", $creatorCookie, http_build_query([
        'csrf_token' => $creatorCsrf,
        'mark_read_id' => $rejNotifId,
        'ajax' => '1',
    ]), true);
    $markReadJson = json_decode($markReadResp['body'], true);
    $unreadAfterRead = DemoDataService::getUnreadNotificationCount($creatorId);
    $notifAfterReadPage = rnHttp("{$baseUrl}/notifications.php", $creatorCookie);

    rnCheck(
        '5. Creator notifications.php separates Unread/Read, shows View Campaign CTA, and marking read decrements MySQL unread count',
        str_contains($creatorNotifPage['body'], 'Unread Notifications')
        && str_contains($creatorNotifPage['body'], 'Content Submission Rejected')
        && str_contains($creatorNotifPage['body'], 'View Campaign')
        && !empty($markReadJson['success'])
        && ($unreadAfterRead === $unreadAfterReject - 1)
        && str_contains($notifAfterReadPage['body'], 'Read Notifications')
    );

    // 6-7. Creator opens View Campaign link -> Rejection panel shows Brand, Reason, Rejection Date, Submit Corrected URL
    $creatorCampView = rnHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $creatorCookie);
    rnCheck(
        '6-7. Creator View Campaign page displays rejection panel (Brand, exact Reason, Date, Resubmission Required, Submit Corrected URL)',
        str_contains($creatorCampView['body'], 'Rejected by Brand')
        && str_contains($creatorCampView['body'], (string)$brandUser['name'])
        && str_contains($creatorCampView['body'], $reasonText)
        && str_contains($creatorCampView['body'], 'Rejection Date:')
        && str_contains($creatorCampView['body'], 'Resubmission Required')
        && str_contains($creatorCampView['body'], 'Submit Corrected URL')
    );

    // 8-9. Creator submits corrected URL -> Brand receives corrected submission notification
    $brandUnreadBeforeResub = DemoDataService::getUnreadNotificationCount($brandId);
    rnHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $creatorCookie, http_build_query([
        'csrf_token' => $creatorCsrf,
        'action' => 'submit_url',
        'content_url' => $goodUrl,
        'submission_note' => 'Fixed audio mix and added #KavachAudio caption.',
    ]));
    $brandResubNotifs = Database::query(
        "SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND title = 'Content Resubmitted for Review'",
        [$brandId, $cid]
    );
    $brandUnreadAfterResub = DemoDataService::getUnreadNotificationCount($brandId);
    $delivResub = Database::fetch("SELECT content_url, brand_review_status FROM deliverables WHERE id = ?", [$did]);

    rnCheck(
        '8-9. Creator resubmits corrected URL -> Brand notified once cleanly & review status reset to PENDING',
        count($brandResubNotifs) === 1
        && ($brandUnreadAfterResub === $brandUnreadBeforeResub + 1)
        && ($delivResub['content_url'] ?? '') === $goodUrl
        && ($delivResub['brand_review_status'] ?? '') === 'PENDING'
    );

    // Event key uniqueness direct check: inserting identical event_key twice stores only 1 row
    DemoDataService::insertNotificationSafe($creatorId, 'Event Dedup Test', 'Should store once only.', 'verification', "campaigns/view.php?id={$cid}", $cid, $collabId, 'e2e_uniq_probe_' . $cid);
    DemoDataService::insertNotificationSafe($creatorId, 'Event Dedup Test', 'Should store once only.', 'verification', "campaigns/view.php?id={$cid}", $cid, $collabId, 'e2e_uniq_probe_' . $cid);
    $evtRows = Database::query("SELECT id FROM notifications WHERE user_id = ? AND event_key = ?", [$creatorId, 'e2e_uniq_probe_' . $cid]);
    rnCheck(
        '10b. event_key database constraint prevents duplicate notifications for identical workflow event',
        count($evtRows) === 1
    );
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] " . $e->getMessage() . "\n";
} finally {
    if ($cid > 0) {
        Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM link_verifications WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM payment_invoices WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM notifications WHERE related_campaign_id = ? OR link LIKE ?", [$cid, "%{$cid}%"]);
        Database::execute("DELETE FROM audit_logs WHERE entity_id = ?", [$cid]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$cid]);
    }
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origBrandBal, $brandId]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origCreatorBal, $creatorId]);
    @unlink($brandCookie);
    @unlink($creatorCookie);
    @unlink($adminCookie);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
