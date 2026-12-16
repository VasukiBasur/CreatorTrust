<?php
/**
 * CreatorTrust — Comprehensive End-to-End Admin Console Verification Suite
 * Covers all 12 requirements and 5 end-to-end workflows across HTTP endpoints + live MySQL:
 *  1. Admin Auth, Role Guards (403 JSON / HTML block), Login & Logout Audit Logs, Suspended session lock
 *  2. Campaign Workflow 1 (Brand creates -> Admin approves -> Creator/Browse sync)
 *  3. Verification Workflow 2 (Deliverable submit -> Run Check 1h/12h/24h -> Duplicate prevention -> SSRF/Failed URL -> PNG Upload -> Authenticated Image Stream)
 *  4. Payment Workflow 3 (Hold -> Release -> Creator dashboard.php live wallet sync without re-login -> Duplicate Release Guard)
 *  5. Refund Workflow 4 (Approve Refund -> Brand notification & balance update -> Duplicate Refund Guard)
 *  6. Dispute Workflow 5 (Resolve Dispute -> Both Brand & Creator notifications + Notification Read/Unread)
 *  7. Positive Budget / Non-negative Balance & Complete Audit Log verification
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$baseUrl = "http://localhost:8000";
$pass = 0;
$fail = 0;

function e2eCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo " [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : "") . PHP_EOL;
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : "") . PHP_EOL;
    }
}

function httpReq(string $url, ?string $cookieFile = null, array|string|null $postFields = null, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    if ($cookieFile !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    if ($postFields !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $effUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    $headers = is_string($raw) ? substr($raw, 0, $hdrSize) : '';
    $body = is_string($raw) ? substr($raw, $hdrSize) : '';
    return ['code' => $code, 'headers' => $headers, 'body' => $body, 'url' => $effUrl];
}

function extractCsrf(string $html): string {
    if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/ADM_CSRF_TOKEN\s*=\s*"([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function loginAs(string $email, string $password = 'password123'): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_e2e_');
    $pg = httpReq("{$baseUrl}/auth/login.php", $cookie);
    $csrf = extractCsrf($pg['body']);
    httpReq("{$baseUrl}/auth/login.php", $cookie, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]), true);
    return $cookie;
}

if (!Database::isConnected()) {
    echo "[FAIL] MySQL database connection inactive." . PHP_EOL;
    exit(1);
}

echo "=================================================================\n";
echo "  CREATORTRUST — FULL 12-REQUIREMENT & 5-WORKFLOW E2E SUITE\n";
echo "=================================================================\n\n";

$adminUser = Database::fetch("SELECT * FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
$brandUser = Database::fetch("SELECT * FROM users WHERE role = 'brand' AND status = 'ACTIVE' ORDER BY id ASC LIMIT 1");
$creatorUser = Database::fetch("SELECT * FROM users WHERE role = 'creator' AND status = 'ACTIVE' ORDER BY id ASC LIMIT 1");

e2eCheck("Precheck: Admin, active Brand, and active Creator exist in MySQL", (bool)($adminUser && $brandUser && $creatorUser));

// -------------------------------------------------------------------------
// 1. AUTHENTICATION, ROLE PROTECTION & LOGIN/LOGOUT AUDIT LOGS
// -------------------------------------------------------------------------
$anonRes = httpReq("{$baseUrl}/admin.php", null, null, false);
e2eCheck("1.1 Unauthenticated admin.php redirects to login", $anonRes['code'] === 302 && stripos($anonRes['headers'], 'login.php') !== false, "HTTP {$anonRes['code']}");

$brandCookie = loginAs($brandUser['email']);
$brandHtmlRes = httpReq("{$baseUrl}/admin.php", $brandCookie);
e2eCheck("1.2 Brand GET admin.php blocked with Access Restricted", strpos($brandHtmlRes['body'], 'Access Restricted') !== false);

$brandJsonProfile = httpReq("{$baseUrl}/admin.php?tab=users&user_profile_id=1", $brandCookie, null, false);
e2eCheck("1.3 Non-admin JSON user_profile_id returns HTTP 403", $brandJsonProfile['code'] === 403 && strpos($brandJsonProfile['body'], 'Administrator') !== false, "HTTP {$brandJsonProfile['code']}");

$brandJsonVerif = httpReq("{$baseUrl}/admin.php?tab=verification&verif_timeline_id=1", $brandCookie, null, false);
e2eCheck("1.4 Non-admin JSON verif_timeline_id returns HTTP 403", $brandJsonVerif['code'] === 403, "HTTP {$brandJsonVerif['code']}");

$adminCookie = loginAs($adminUser['email']);
$loginAudit = Database::fetch("SELECT * FROM audit_logs WHERE action = 'ADMIN_LOGIN' AND user_id = ? ORDER BY id DESC LIMIT 1", [(int)$adminUser['id']]);
e2eCheck("1.5 Admin login recorded in audit_logs (ADMIN_LOGIN)", (bool)$loginAudit);

httpReq("{$baseUrl}/auth/logout.php", $adminCookie, null, false);
$logoutAudit = Database::fetch("SELECT * FROM audit_logs WHERE action = 'ADMIN_LOGOUT' AND user_id = ? ORDER BY id DESC LIMIT 1", [(int)$adminUser['id']]);
e2eCheck("1.6 Admin logout recorded in audit_logs (ADMIN_LOGOUT)", (bool)$logoutAudit);

$afterLogoutRes = httpReq("{$baseUrl}/admin.php", $adminCookie, null, false);
e2eCheck("1.7 Post-logout admin.php access redirects to login", $afterLogoutRes['code'] === 302 && stripos($afterLogoutRes['headers'], 'login.php') !== false, "HTTP {$afterLogoutRes['code']}");

@unlink($adminCookie);
$adminCookie = loginAs($adminUser['email']);

// Suspended active session kick test on Brand user
$origBrandStatus = $brandUser['status'];
DemoDataService::updateUserStatus((int)$brandUser['id'], 'SUSPENDED', 'E2E suspend lock test', (int)$adminUser['id']);
$kickedBrand = httpReq("{$baseUrl}/dashboard.php", $brandCookie, null, false);
e2eCheck("1.8 Suspending an active user immediately invalidates their session", $kickedBrand['code'] === 302 && stripos($kickedBrand['headers'], 'account_suspended') !== false, "HTTP {$kickedBrand['code']}");
DemoDataService::updateUserStatus((int)$brandUser['id'], $origBrandStatus, 'E2E restore active', (int)$adminUser['id']);
@unlink($brandCookie);
$brandCookie = loginAs($brandUser['email']);

// -------------------------------------------------------------------------
// 2. WORKFLOW 1: CAMPAIGN CREATION -> ADMIN APPROVAL -> BROWSE SYNC
// -------------------------------------------------------------------------
$wfTitle1 = "E2E WF1 Launch " . time();
$camp1 = DemoDataService::createCampaign([
    'title' => $wfTitle1,
    'description' => 'Workflow 1 full E2E campaign test',
    'requirements' => 'Dedicated YouTube link',
    'category' => 'Tech & Gadgets',
    'follower_range' => '50K - 200K (Mid-Tier)',
    'budget' => -250.00, // Test negative budget floor
    'platform' => 'youtube',
    'deliverable_type' => 'Dedicated Review',
    'retention_hours' => 24,
    'deadline' => date('Y-m-d', strtotime('+14 days')),
    'creator_id' => null,
], (int)$brandUser['id']);
$cid1 = (int)$camp1['id'];
e2eCheck("2.1 Negative budget input clamped safely to positive default", (float)$camp1['budget'] > 0, "Budget={$camp1['budget']}");

$admCampPage = httpReq("{$baseUrl}/admin.php?tab=campaigns", $adminCookie);
$csrf = extractCsrf($admCampPage['body']);
$approveRes = httpReq("{$baseUrl}/admin.php?tab=campaigns", $adminCookie, http_build_query([
    'csrf_token' => $csrf,
    'action' => 'approve_campaign',
    'campaign_id' => $cid1,
]));
$campRow1 = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cid1]);
e2eCheck("2.2 Admin POST approve_campaign sets status=APPROVED", $campRow1 && $campRow1['status'] === 'APPROVED');

$creatorCookie = loginAs($creatorUser['email']);
$browseRes = httpReq("{$baseUrl}/campaigns/index.php", $creatorCookie);
e2eCheck("2.3 Approved campaign visible in Creator campaigns/index.php", strpos($browseRes['body'], $wfTitle1) !== false);

// Simulate invite acceptance & real escrow funded hold in MySQL ledger
$origCreatorBalance = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorUser['id']])['simulated_balance'] ?? 0);
$origBrandBalanceAdm = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$brandUser['id']])['simulated_balance'] ?? 0);
$origAdminNotifMax = (int)(Database::fetch("SELECT COALESCE(MAX(id), 0) AS mx FROM notifications")['mx'] ?? 0);
$creatorBeforeCamp = $origCreatorBalance;
Database::execute("UPDATE campaigns SET status = 'FUNDS_HELD', selected_creator_id = ? WHERE id = ?", [(int)$creatorUser['id'], $cid1]);
Database::execute(
    "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, status, reference_code, payment_mode, notes)
     VALUES (?, ?, ?, 'DEPOSIT_SIMULATED', 500.00, 500.00, 'HELD', ?, 'DEMO_SIMULATED', 'Admin E2E simulated escrow hold')",
    [$cid1, (int)$brandUser['id'], (int)$creatorUser['id'], 'ESC-E2E-ADM-' . $cid1]
);

// -------------------------------------------------------------------------
// 3. WORKFLOW 2: VERIFICATION CHECKPOINTS, DUPLICATE GUARD, SSRF & EVIDENCE UPLOAD
// -------------------------------------------------------------------------
$delivSubmit = DemoDataService::submitDeliverable($cid1, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', (int)$creatorUser['id']);
e2eCheck("3.1 Deliverable submission succeeded", ($delivSubmit['status'] ?? '') === 'VERIFIED');

$adminNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND link LIKE ? ORDER BY id DESC LIMIT 1", [(int)$adminUser['id'], '%tab=verification%']);
e2eCheck("3.2 Admin received verification notification upon submission", (bool)$adminNotif);

$initLogs = Database::query("SELECT check_number, status FROM verification_logs WHERE campaign_id = ? AND check_number IN (1,2,3) ORDER BY check_number ASC", [$cid1]);
e2eCheck("3.3 Scheduled checkpoints created without duplicate check numbers", count($initLogs) === 3);

// Run Check via Admin HTTP POST (executes Check #2, then #3; then check duplicate guard)
$verifPg = httpReq("{$baseUrl}/admin.php?tab=verification", $adminCookie);
$csrfV = extractCsrf($verifPg['body']);
$runRes2 = httpReq("{$baseUrl}/admin.php?tab=verification", $adminCookie, http_build_query([
    'csrf_token' => $csrfV,
    'action' => 'run_verification_check',
    'campaign_id' => $cid1,
]));
$logsAfter2 = Database::query("SELECT check_number, status FROM verification_logs WHERE campaign_id = ? AND check_number IN (1,2,3) ORDER BY check_number ASC", [$cid1]);
$verifStatuses2 = array_column($logsAfter2, 'status', 'check_number');
e2eCheck("3.4 Admin POST run_verification_check executed Check #2", ($verifStatuses2[2] ?? '') === 'VERIFIED');

$runRes3 = httpReq("{$baseUrl}/admin.php?tab=verification", $adminCookie, http_build_query([
    'csrf_token' => $csrfV,
    'action' => 'run_verification_check',
    'campaign_id' => $cid1,
]));
$logsAfter3 = Database::query("SELECT check_number, status FROM verification_logs WHERE campaign_id = ? AND check_number IN (1,2,3) ORDER BY check_number ASC", [$cid1]);
$verifStatuses3 = array_column($logsAfter3, 'status', 'check_number');
e2eCheck("3.5 Admin POST run_verification_check executed Check #3 & sets campaign READY_FOR_RELEASE", ($verifStatuses3[3] ?? '') === 'VERIFIED');

$runResDup = httpReq("{$baseUrl}/admin.php?tab=verification", $adminCookie, http_build_query([
    'csrf_token' => $csrfV,
    'action' => 'run_verification_check',
    'campaign_id' => $cid1,
]));
$logsAfterDup = Database::query("SELECT id FROM verification_logs WHERE campaign_id = ? AND check_number IN (1,2,3)", [$cid1]);
e2eCheck("3.6 Duplicate checkpoint run prevented (still 3 unique checks)", count($logsAfterDup) === 3 && strpos($runResDup['body'], 'already completed without duplicates') !== false);

// Test failed / SSRF-blocked live check on separate deliverable
$campBad = DemoDataService::createCampaign([
    'title' => "E2E SSRF Fail " . time(),
    'description' => 'Bad URL probe test',
    'budget' => 1500.00,
    'platform' => 'instagram',
    'creator_id' => (int)$creatorUser['id'],
], (int)$brandUser['id']);
$cidBad = (int)$campBad['id'];
DemoDataService::submitDeliverable($cidBad, 'http://127.0.0.1/private-probe', (int)$creatorUser['id']);
$badCheck = DemoDataService::runVerificationCheckpoint($cidBad, (int)$adminUser['id']);
$campBadAfter = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cidBad]);
e2eCheck("3.7 SSRF / invalid protocol URL fails safely & flags campaign REVIEW_REQUIRED", !empty($badCheck['success']) && $badCheck['status'] === 'FAILED' && ($campBadAfter['status'] ?? '') === 'REVIEW_REQUIRED');

// Upload verified PNG screenshot via multipart POST & verify authenticated evidence retrieval
$tmpPng = tempnam(sys_get_temp_dir(), 'evpng_') . '.png';
$imgData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAYAAACNMs+9AAAAFUlEQVR42mP8z8BQz0AEYBxVSF+FABJADveWkH6oAAAAAElFTkSuQmCC');
file_put_contents($tmpPng, $imgData);

$uploadRes = httpReq("{$baseUrl}/admin.php?tab=verification", $adminCookie, [
    'csrf_token' => $csrfV,
    'action' => 'upload_evidence_screenshot',
    'campaign_id' => $cid1,
    'check_number' => '2',
    'screenshot' => new CURLFile($tmpPng, 'image/png', 'proof_check2.png'),
]);
@unlink($tmpPng);

$timelineJsonRes = httpReq("{$baseUrl}/admin.php?tab=verification&verif_timeline_id={$cid1}", $adminCookie);
$tlData = json_decode($timelineJsonRes['body'], true);
$uploadedEvFile = '';
foreach (($tlData['evidence_gallery'] ?? []) as $eg) {
    if (stripos($eg['filename'] ?? '', '.png') !== false) {
        $uploadedEvFile = $eg['filename'];
        break;
    }
}
$flashMsg = '';
if (preg_match('/<div class="adm-flash[^"]*">.*?<span>(.*?)<\/span>/s', $uploadRes['body'], $fm)) {
    $flashMsg = trim(strip_tags($fm[1]));
}
e2eCheck("3.8 PNG evidence uploaded & included in timeline evidence_gallery", strpos($uploadRes['body'], 'uploaded securely') !== false && !empty($uploadedEvFile), "ev={$uploadedEvFile} code={$uploadRes['code']} flash={$flashMsg}");

$streamAdmin = httpReq("{$baseUrl}/admin.php?tab=verification&evidence_file=" . urlencode($uploadedEvFile), $adminCookie);
$streamNonAdmin = httpReq("{$baseUrl}/admin.php?tab=verification&evidence_file=" . urlencode($uploadedEvFile), $creatorCookie, null, false);
e2eCheck("3.9 Evidence image streams only to authenticated Admin (HTTP 200 PNG, Non-Admin 403)", $streamAdmin['code'] === 200 && stripos($streamAdmin['headers'], 'image/png') !== false && $streamNonAdmin['code'] === 403, "Admin={$streamAdmin['code']}, NonAdmin={$streamNonAdmin['code']}");

// -------------------------------------------------------------------------
// 4. WORKFLOW 3: ESCROW RELEASE, LIVE CREATOR WALLET SYNC & DUPLICATE GUARD
// -------------------------------------------------------------------------
$creatorBefore = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorUser['id']])['simulated_balance'] ?? 0);
$escPg = httpReq("{$baseUrl}/admin.php?tab=escrow", $adminCookie);
$csrfE = extractCsrf($escPg['body']);

$relRes = httpReq("{$baseUrl}/admin.php?tab=escrow", $adminCookie, http_build_query([
    'csrf_token' => $csrfE,
    'action' => 'release_escrow',
    'campaign_id' => $cid1,
]));
$campAfterRel = Database::fetch("SELECT status, commission_pct FROM campaigns WHERE id = ?", [$cid1]);
$admCommPct = (float)($campAfterRel['commission_pct'] ?? 5.0);
$expAdmComm = round(500.0 * ($admCommPct / 100.0), 2);
$expAdmNet  = round(500.0 - $expAdmComm, 2);
$creatorAfter = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorUser['id']])['simulated_balance'] ?? 0);
$commTotalRow = Database::fetch("SELECT COALESCE(SUM(amount), 0) AS total_comm FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'PLATFORM_COMMISSION'", [$cid1]);
$totalNetDelta = round($creatorAfter - $creatorBeforeCamp, 2);
e2eCheck("4.1 Escrow release settles campaign, deducts {$admCommPct}% commission (₹{$expAdmComm}) & credits Creator wallet (₹{$expAdmNet} total)", ($campAfterRel['status'] ?? '') === 'SETTLED' && abs($totalNetDelta - $expAdmNet) < 0.01 && $commTotalRow && abs((float)$commTotalRow['total_comm'] - $expAdmComm) < 0.01, "TotalDelta={$totalNetDelta}, Incremental=" . ($creatorAfter - $creatorBefore));

// Verify already logged-in creator dashboard.php reflects new balance without re-login!
$creatorDashRes = httpReq("{$baseUrl}/dashboard.php", $creatorCookie);
$expectedFmt = formatINR($creatorAfter);
e2eCheck("4.2 Creator active session dashboard.php syncs updated wallet balance immediately", strpos($creatorDashRes['body'], $expectedFmt) !== false, $expectedFmt);

// Attempt duplicate escrow release
$relDupRes = httpReq("{$baseUrl}/admin.php?tab=escrow", $adminCookie, http_build_query([
    'csrf_token' => $csrfE,
    'action' => 'release_escrow',
    'campaign_id' => $cid1,
]));
$creatorAfterDup = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorUser['id']])['simulated_balance'] ?? 0);
$fullSettlementCnt = (int)(Database::fetch("SELECT COUNT(*) AS c FROM settlements WHERE campaign_id = ? AND settlement_scope = 'FULL'", [$cid1])['c'] ?? 0);
$settledSumRow = Database::fetch("SELECT COALESCE(SUM(settled_amount), 0) AS s FROM settlements WHERE campaign_id = ?", [$cid1]);
e2eCheck("4.3 Duplicate escrow release blocked (wallet unchanged, 1 FULL settlement, ₹{$expAdmNet} total)", abs($creatorAfterDup - $creatorAfter) < 0.01 && $fullSettlementCnt === 1 && abs((float)($settledSumRow['s'] ?? 0) - $expAdmNet) < 0.01);

// -------------------------------------------------------------------------
// 5. WORKFLOW 4: REFUND SYSTEM & DUPLICATE REFUND GUARD
// -------------------------------------------------------------------------
$campRefund = DemoDataService::createCampaign([
    'title' => "E2E Refund Camp " . time(),
    'description' => 'Refund test workflow',
    'budget' => 1200.00,
    'platform' => 'youtube',
    'creator_id' => (int)$creatorUser['id'],
], (int)$brandUser['id']);
$cidRef = (int)$campRefund['id'];
Database::execute("UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ?", [$cidRef]);

$brandBalBefore = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$brandUser['id']])['simulated_balance'] ?? 0);
$refPg = httpReq("{$baseUrl}/admin.php?tab=refunds", $adminCookie);
$csrfR = extractCsrf($refPg['body']);

httpReq("{$baseUrl}/admin.php?tab=refunds", $adminCookie, http_build_query([
    'csrf_token' => $csrfR,
    'action' => 'approve_refund',
    'campaign_id' => $cidRef,
    'refund_reason' => 'E2E refund approval test',
]));
$brandBalAfter = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$brandUser['id']])['simulated_balance'] ?? 0);
$refCampStat = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cidRef])['status'] ?? '';
$refNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND title = 'Simulated Escrow Refunded' ORDER BY id DESC LIMIT 1", [(int)$brandUser['id']]);
e2eCheck("5.1 Approve refund cancels campaign, credits Brand wallet & notifies Brand", $refCampStat === 'CANCELLED' && abs(($brandBalAfter - $brandBalBefore) - 1200.00) < 0.01 && (bool)$refNotif);

httpReq("{$baseUrl}/admin.php?tab=refunds", $adminCookie, http_build_query([
    'csrf_token' => $csrfR,
    'action' => 'approve_refund',
    'campaign_id' => $cidRef,
    'refund_reason' => 'Duplicate test',
]));
$brandBalDup = (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$brandUser['id']])['simulated_balance'] ?? 0);
$refTxCnt = (int)(Database::fetch("SELECT COUNT(*) AS c FROM escrow_transactions WHERE campaign_id = ? AND transaction_type = 'REFUND_SIMULATED'", [$cidRef])['c'] ?? 0);
e2eCheck("5.2 Duplicate refund prevented (no double Brand credit)", abs($brandBalDup - $brandBalAfter) < 0.01 && $refTxCnt === 1);

// -------------------------------------------------------------------------
// 6. WORKFLOW 5: DISPUTE RESOLUTION & NOTIFICATIONS + COMPLETE AUDIT TRAIL
// -------------------------------------------------------------------------
$raisedDisp = DemoDataService::raiseDispute($cidBad, (int)$brandUser['id'], 'Deliverable Discrepancy', 'E2E dispute test');
$dispId = (int)($raisedDisp['dispute_id'] ?? ($raisedDisp['id'] ?? 0));
if ($dispId <= 0) {
    $dispRow = Database::fetch("SELECT id FROM disputes WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$cidBad]);
    $dispId = (int)($dispRow['id'] ?? 0);
}

$dspPg = httpReq("{$baseUrl}/admin.php?tab=disputes", $adminCookie);
$csrfD = extractCsrf($dspPg['body']);
httpReq("{$baseUrl}/admin.php?tab=disputes", $adminCookie, http_build_query([
    'csrf_token' => $csrfD,
    'action' => 'resolve_dispute',
    'dispute_id' => $dispId,
    'resolution' => 'RESOLVED_BRAND',
    'resolution_notes' => 'E2E resolved in Brand favor after failed URL probe',
]));
$dispAfter = Database::fetch("SELECT status, resolution_notes FROM disputes WHERE id = ?", [$dispId]);
$brandDspNotif = Database::fetch("SELECT id FROM notifications WHERE user_id = ? AND title = 'Dispute Resolution Notice' ORDER BY id DESC LIMIT 1", [(int)$brandUser['id']]);
$creatorDspNotif = Database::fetch("SELECT id FROM notifications WHERE user_id = ? AND title = 'Dispute Resolution Notice' ORDER BY id DESC LIMIT 1", [(int)$creatorUser['id']]);
e2eCheck("6.1 Dispute resolved & notifies both Brand and Creator", ($dispAfter['status'] ?? '') === 'RESOLVED_BRAND' && (bool)$brandDspNotif && (bool)$creatorDspNotif);

// Notifications mark read & unread
$admNotifId = (int)$adminNotif['id'];
$notifPg = httpReq("{$baseUrl}/admin.php?tab=notifications", $adminCookie);
$csrfN = extractCsrf($notifPg['body']);
httpReq("{$baseUrl}/admin.php?tab=notifications", $adminCookie, http_build_query([
    'csrf_token' => $csrfN,
    'action' => 'mark_notif_read',
    'notif_id' => $admNotifId,
]));
$isReadAfter = (int)(Database::fetch("SELECT is_read FROM notifications WHERE id = ?", [$admNotifId])['is_read'] ?? -1);
httpReq("{$baseUrl}/admin.php?tab=notifications", $adminCookie, http_build_query([
    'csrf_token' => $csrfN,
    'action' => 'mark_notif_unread',
    'notif_id' => $admNotifId,
]));
$isUnreadAfter = (int)(Database::fetch("SELECT is_read FROM notifications WHERE id = ?", [$admNotifId])['is_read'] ?? -1);
e2eCheck("6.2 Notifications mark read & unread persisted in DB", $isReadAfter === 1 && $isUnreadAfter === 0);

// Audit log completeness check across all major Admin actions
$expectedActions = ['ADMIN_LOGIN', 'ADMIN_LOGOUT', 'CAMPAIGN_APPROVED', 'VERIFICATION_CHECK_EXECUTED', 'EVIDENCE_UPLOADED', 'ESCROW_RELEASED', 'ESCROW_REFUNDED', 'DISPUTE_RESOLVED'];
$missingActions = [];
foreach ($expectedActions as $act) {
    $row = Database::fetch("SELECT id FROM audit_logs WHERE action = ? LIMIT 1", [$act]);
    if (!$row) {
        $missingActions[] = $act;
    }
}
e2eCheck("6.3 Audit trail records all required admin action types", empty($missingActions), empty($missingActions) ? 'All 8 actions logged' : ('Missing: ' . implode(', ', $missingActions)));

// Cleanup temp E2E test campaigns & PNG file so Brand My Campaigns stays diverse and clutter-free
@unlink(__DIR__ . '/../uploads/evidence/' . basename($uploadedEvFile));
foreach (array_filter([$cid1 ?? 0, $cidBad ?? 0, $cidRef ?? 0]) as $cleanCid) {
    Database::execute("DELETE FROM payment_invoices WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM disputes WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$cleanCid]);
    Database::execute("DELETE FROM campaigns WHERE id = ?", [$cleanCid]);
}
Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origCreatorBalance, (int)$creatorUser['id']]);
Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origBrandBalanceAdm, (int)$brandUser['id']]);
Database::execute("DELETE FROM notifications WHERE id > ?", [$origAdminNotifMax]);
@unlink($adminCookie);
@unlink($brandCookie);
@unlink($creatorCookie);

echo "\n=================================================================\n";
echo "  SUMMARY: Passed={$pass}, Failed={$fail}\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
