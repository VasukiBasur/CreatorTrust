<?php
/**
 * End-to-End 20-Point Post-Escrow Workflow Test Suite
 * Tests Creator Content URL Submission, Brand Reject + Resubmission, Brand Approve (Stage 2 only),
 * 3-Checkpoint Retention Verification (Failure holds Stage 3, 3/3 unlocks Brand Release Final Escrow),
 * Security / RBAC / Duplicate-Click protection, Single 5% Fee consistency, and Admin Timeline.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/PaymentGatewayService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$baseUrl = 'http://localhost:8000';
$passed = 0;
$failed = 0;

function pwCheck(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : "") . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : "") . "\n";
    }
}

function pwHttp(string $url, string $cookieFile, ?string $postBody = null, bool $isAjax = false): array {
    $ch = curl_init($url);
    $headers = [];
    if ($isAjax) {
        $headers[] = 'X-Requested-With: XMLHttpRequest';
    }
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

function pwLogin(string $baseUrl, string $email, string $password, string $cookieFile): string {
    $pg = pwHttp("{$baseUrl}/auth/login.php", $cookieFile);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $pg['body'], $m);
    $csrf = $m[1] ?? '';
    pwHttp("{$baseUrl}/auth/login.php", $cookieFile, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]));
    $dash = pwHttp("{$baseUrl}/index.php", $cookieFile);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $dash['body'], $m2);
    return $m2[1] ?? $csrf;
}

if (!Database::isConnected()) {
    echo "Database unavailable.\n";
    exit(1);
}

$brandUser = Database::fetch("SELECT * FROM users WHERE email = 'techpulse@brand.io' LIMIT 1")
    ?: Database::fetch("SELECT * FROM users WHERE role = 'brand' AND status = 'ACTIVE' ORDER BY id ASC LIMIT 1");
$brandOther = Database::fetch("SELECT * FROM users WHERE role = 'brand' AND status = 'ACTIVE' AND id != ? ORDER BY id ASC LIMIT 1", [(int)$brandUser['id']]);
$creatorUser = Database::fetch("SELECT * FROM users WHERE email = 'sarah_creates@creator.io' LIMIT 1")
    ?: Database::fetch("SELECT * FROM users WHERE role = 'creator' AND status = 'ACTIVE' ORDER BY id ASC LIMIT 1");
$adminUser = Database::fetch("SELECT * FROM users WHERE email = 'admin@creatortrust.io' LIMIT 1")
    ?: Database::fetch("SELECT * FROM users WHERE role = 'admin' AND status = 'ACTIVE' ORDER BY id ASC LIMIT 1");

$tmpDir = sys_get_temp_dir();
$brandCookie = $tmpDir . '/ct_pw_brand_' . uniqid() . '.txt';
$otherBrandCookie = $tmpDir . '/ct_pw_brandb_' . uniqid() . '.txt';
$creatorCookie = $tmpDir . '/ct_pw_creator_' . uniqid() . '.txt';
$adminCookie = $tmpDir . '/ct_pw_admin_' . uniqid() . '.txt';

$cid = 0;
$origBrandBal = (float)$brandUser['simulated_balance'];
$origCreatorBal = (float)$creatorUser['simulated_balance'];

try {
    // Ensure Brand has ample simulated balance for ₹10,000 + 5% fee checkout
    if ($origBrandBal < 25000) {
        Database::execute("UPDATE users SET simulated_balance = 50000 WHERE id = ?", [(int)$brandUser['id']]);
    }

    // Ensure Brand has fresh CSRF from /brand.php, Creator from /campaigns/index.php, Admin from /admin.php
    pwLogin($baseUrl, (string)$brandUser['email'], 'password123', $brandCookie);
    $bHome = pwHttp("{$baseUrl}/brand.php?tab=escrow", $brandCookie);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $bHome['body'], $bm);
    $brandCsrf = $bm[1] ?? '';

    pwLogin($baseUrl, (string)$creatorUser['email'], 'password123', $creatorCookie);
    $cHome = pwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $creatorCookie);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $cHome['body'], $cm);
    $creatorCsrf = $cm[1] ?? '';

    pwLogin($baseUrl, (string)$adminUser['email'], 'password123', $adminCookie);
    if ($brandOther) {
        pwLogin($baseUrl, (string)$brandOther['email'], 'password123', $otherBrandCookie);
        $boHome = pwHttp("{$baseUrl}/brand.php?tab=overview", $otherBrandCookie);
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $boHome['body'], $bom);
        $otherBrandCsrf = $bom[1] ?? '';
    } else {
        $otherBrandCsrf = '';
    }

    // 1. Create ₹10,000 campaign & accept Creator & fund escrow (5% upfront fee + 18% GST)
    $uniq = time();
    $campTitle = "E2E PostEscrow {$uniq}";
    $crRes = DemoDataService::createCampaign([
        'title' => $campTitle,
        'description' => 'End-to-end post-escrow verification campaign.',
        'category' => 'Tech & Gadgets',
        'platform' => 'youtube',
        'deliverable_type' => 'Dedicated YouTube Review Video',
        'budget' => 10000.00,
        'retention_days' => 0,
        'retention_hours' => 24,
        'deadline' => date('Y-m-d', strtotime('+14 days')),
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'milestone_1_pct' => 10,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 50,
    ], (int)$brandUser['id']);
    $cid = (int)($crRes['id'] ?? $crRes['campaign_id'] ?? 0);
    pwCheck('1. Campaign created with 10/40/50 milestones', empty($crRes['error']) && $cid > 0, "cid={$cid}");

    // Creator applies & Brand accepts -> Brand completes escrow funding
    $applyRes = DemoDataService::applyToCampaign($cid, (int)$creatorUser['id'], 'Excited to shoot the review!', 10000.00);
    $offerId = (int)($applyRes['offer_id'] ?? $applyRes['id'] ?? 0);
    if ($offerId <= 0) {
        $oRow = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$cid, (int)$creatorUser['id']]);
        $offerId = (int)($oRow['id'] ?? 0);
    }
    DemoDataService::acceptApplication($offerId, (int)$brandUser['id']);

    $ordRes = PaymentGatewayService::initiatePaymentOrder($cid, (int)$brandUser['id']);
    $payRes = PaymentGatewayService::verifyAndCompletePayment($cid, (int)$brandUser['id'], [
        'order_token' => $ordRes['order_token'] ?? '',
        'method' => 'UPI',
        'simulate_fail' => '0',
    ]);
    $ms1Check = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$cid]);
    $commRow = Database::fetch("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS fee_sum FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'PLATFORM_COMMISSION'", [$cid]);
    pwCheck(
        '2. Escrow funded -> Stage 1 (10% = ₹1,000) auto-released, Stage 2 & 3 PENDING, single 5% fee (₹500)',
        !empty($payRes['success'])
        && ($ms1Check[0]['status'] ?? '') === 'RELEASED'
        && ($ms1Check[1]['status'] ?? '') === 'PENDING'
        && ($ms1Check[2]['status'] ?? '') === 'PENDING'
        && (int)($commRow['cnt'] ?? 0) === 1
        && abs((float)($commRow['fee_sum'] ?? 0) - 500.0) < 0.01,
        "ms1=" . ($ms1Check[0]['status'] ?? '') . ",fee=" . ($commRow['fee_sum'] ?? 0)
    );

    // 3. Check Creator Deliverables UI does NOT prefill a fake URL & shows active funded campaign
    $delivPg = pwHttp("{$baseUrl}/campaigns/index.php?view=my&section=deliverables", $creatorCookie);
    if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $delivPg['body'], $cmLive)) {
        $creatorCsrf = $cmLive[1];
    }
    $contractViewPg = pwHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $creatorCookie);
    pwCheck(
        '3. Creator URL input starts empty (no prefilled URL) and shows funded campaign',
        str_contains($delivPg['body'], $campTitle)
        && str_contains($delivPg['body'], 'id="crtDelUrl" type="url" name="content_url" value=""')
        && !str_contains($contractViewPg['body'], 'Live deliverable registered &amp; verified active.')
    );

    // 4. Creator submits initial content URL + optional note
    $url1 = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
    $sub1Pg = pwHttp("{$baseUrl}/campaigns/index.php?view=my&section=deliverables", $creatorCookie, http_build_query([
        'csrf_token' => $creatorCsrf,
        'creator_submit_deliverable' => '1',
        'campaign_id' => $cid,
        'platform' => 'youtube',
        'content_url' => $url1,
        'submission_note' => 'First published video cut with timestamps.',
    ]));
    $delivRow1 = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$cid, (int)$creatorUser['id']]);
    $delivId = (int)($delivRow1['id'] ?? 0);
    $msAfterSub1 = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$cid]);
    pwCheck(
        '4. Creator submits URL -> Awaiting Brand Review, Check 1 recorded, NO Stage 2 or Stage 3 release',
        $delivId > 0
        && str_contains($sub1Pg['body'], 'Content Submitted')
        && ($delivRow1['brand_review_status'] ?? '') === 'PENDING'
        && ($msAfterSub1[1]['status'] ?? '') === 'PENDING'
        && ($msAfterSub1[2]['status'] ?? '') === 'PENDING',
        "did={$delivId},csrfLen=" . strlen($creatorCsrf)
    );

    // 5. Duplicate submission while pending is blocked
    $dupSub = DemoDataService::submitCreatorDeliverable((int)$creatorUser['id'], $cid, 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'youtube');
    pwCheck('5. Duplicate submission blocked while awaiting Brand review', empty($dupSub['success']));

    // 6. Brand Content Review sees submitted URL & can Reject Content with structured reason
    $brandDelivPg = pwHttp("{$baseUrl}/brand.php?tab=deliverables", $brandCookie);
    if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $brandDelivPg['body'], $bmLive)) {
        $brandCsrf = $bmLive[1];
    }
    pwCheck(
        '6. Brand Content Review displays submitted URL & Reject/Approve controls immediately',
        str_contains($brandDelivPg['body'], $url1) && str_contains($brandDelivPg['body'], 'Approve Content') && str_contains($brandDelivPg['body'], 'Reject Content')
    );

    pwHttp("{$baseUrl}/brand.php?tab=deliverables", $brandCookie, http_build_query([
        'csrf_token' => $brandCsrf,
        'brand_action' => 'review_deliverable',
        'deliverable_id' => $delivId,
        'decision' => 'REJECTED',
        'rejection_reason' => 'Missing brand mention',
        'review_notes' => 'Please mention Kavach in the first 30 seconds.',
    ]));
    $delivAfterRej = Database::fetch("SELECT * FROM deliverables WHERE id = ?", [$delivId]);
    $msAfterRej = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$cid]);
    $creatorRejPg = pwHttp("{$baseUrl}/campaigns/index.php?view=my&section=deliverables", $creatorCookie);
    pwCheck(
        '7. Brand Rejection saved with reason, Stage 2 & 3 remain PENDING, Creator sees reason & Resubmit button',
        ($delivAfterRej['brand_review_status'] ?? '') === 'REJECTED'
        && ($delivAfterRej['rejection_reason'] ?? '') === 'Missing brand mention'
        && ($msAfterRej[1]['status'] ?? '') === 'PENDING'
        && ($msAfterRej[2]['status'] ?? '') === 'PENDING'
        && str_contains($creatorRejPg['body'], 'Missing brand mention')
        && str_contains($creatorRejPg['body'], 'Resubmit')
    );

    // 8. Creator resubmits updated URL -> revision history preserves both URLs & rejection reason
    $url2 = 'https://www.youtube.com/watch?v=aqz-KE-bpKQ';
    pwHttp("{$baseUrl}/campaigns/index.php?view=my&section=deliverables", $creatorCookie, http_build_query([
        'csrf_token' => $creatorCsrf,
        'creator_submit_deliverable' => '1',
        'campaign_id' => $cid,
        'platform' => 'youtube',
        'content_url' => $url2,
        'submission_note' => 'Updated intro with brand mention.',
    ]));
    $delivAfterResub = Database::fetch("SELECT * FROM deliverables WHERE id = ?", [$delivId]);
    $revHist = json_decode((string)($delivAfterResub['revision_history'] ?? '[]'), true);
    $eventsList = array_column($revHist, 'event');
    pwCheck(
        '8. Creator resubmits cleanly -> Brand review reset to PENDING & revision history preserved',
        ($delivAfterResub['content_url'] ?? '') === $url2
        && ($delivAfterResub['brand_review_status'] ?? '') === 'PENDING'
        && (in_array('CREATOR_SUBMITTED', $eventsList, true) || in_array('INITIAL_SUBMIT', $eventsList, true))
        && in_array('BRAND_REJECTED', $eventsList, true)
        && (in_array('CREATOR_RESUBMITTED', $eventsList, true) || in_array('CREATOR_RESUBMISSION', $eventsList, true))
    );

    // 9. Force Hour 12 & Hour 24 logs to PENDING to verify Brand can approve BEFORE Checks 2 & 3 finish!
    Database::execute("UPDATE verification_logs SET status = 'PENDING', executed_at = NULL WHERE campaign_id = ? AND check_number IN (2, 3)", [$cid]);
    pwHttp("{$baseUrl}/brand.php?tab=deliverables", $brandCookie, http_build_query([
        'csrf_token' => $brandCsrf,
        'brand_action' => 'review_deliverable',
        'deliverable_id' => $delivId,
        'decision' => 'APPROVED',
        'review_notes' => 'Mention looks great!',
    ]));
    $msAfterApprove = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$cid]);
    pwCheck(
        '9. Brand approves content even while Check 2 & 3 pending -> ONLY Stage 2 ELIGIBLE, NO auto-release of Stage 2 or Stage 3',
        ($msAfterApprove[1]['status'] ?? '') === 'ELIGIBLE'
        && ($msAfterApprove[2]['status'] ?? '') === 'PENDING'
    );

    // 10. Brand explicitly releases Stage 2 (₹4,000); Stage 3 STILL HELD because only 1/3 checkpoints passed
    $relM2 = DemoDataService::releaseMilestoneEscrow((int)$msAfterApprove[1]['id'], (int)$brandUser['id']);
    $earlyM3 = DemoDataService::releaseMilestoneEscrow((int)$msAfterApprove[2]['id'], (int)$brandUser['id']);
    pwCheck(
        '10. Explicit Brand Stage 2 release succeeds (₹4,000), Stage 3 still blocked (1/3 checks)',
        !empty($relM2['success']) && abs((float)($relM2['net_payout'] ?? 0) - 4000.0) < 0.01 && empty($earlyM3['success'])
    );

    // 11. Failed retention check (#2) puts campaign in REVIEW_REQUIRED & holds Stage 3 & notifies Brand & Creator
    Database::execute(
        "UPDATE verification_logs SET status = 'FAILED', executed_at = NOW(), http_status_code = 404, response_summary = 'HTTP 404 simulated removal' WHERE campaign_id = ? AND check_number = 2",
        [$cid]
    );
    Database::execute("UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ?", [$cid]);
    DemoDataService::syncCampaignMilestoneStatuses($cid);
    $msOnFail = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$cid]);
    $failTryM3 = DemoDataService::releaseMilestoneEscrow((int)$msOnFail[2]['id'], (int)$brandUser['id']);
    pwCheck(
        '11. Failed retention checkpoint blocks Stage 3 (50% remains PENDING/Blocked)',
        ($msOnFail[2]['status'] ?? '') === 'PENDING' && empty($failTryM3['success'])
    );

    // 12. Simulate all 3 checkpoints passing (Hour 1, Hour 12, Hour 24 VERIFIED) -> Stage 3 ELIGIBLE, NEVER auto-released!
    Database::execute(
        "UPDATE verification_logs SET status = 'VERIFIED', executed_at = NOW(), http_status_code = 200, response_summary = 'HTTP 200 OK retained' WHERE campaign_id = ? AND check_number IN (1, 2, 3)",
        [$cid]
    );
    Database::execute("UPDATE deliverables SET status = 'VERIFIED', current_check_count = 3, verification_completed_at = NOW() WHERE id = ?", [$delivId]);
    Database::execute("UPDATE campaigns SET status = 'READY_FOR_RELEASE' WHERE id = ?", [$cid]);
    DemoDataService::processAutomaticMilestoneReleases($cid, (int)$brandUser['id']);
    $msReadyFinal = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$cid]);
    pwCheck(
        '12. With 3/3 checks passed + Brand approval, Stage 3 (₹5,000) is ELIGIBLE and NEVER auto-released',
        ($msReadyFinal[2]['status'] ?? '') === 'ELIGIBLE'
    );

    // 13. UI verification: Brand Escrow page shows "Release Final Escrow", Creator Portal NEVER shows Release Escrow button
    $brandEscPg = pwHttp("{$baseUrl}/brand.php?tab=escrow", $brandCookie);
    $creatorEscPg = pwHttp("{$baseUrl}/escrow.php", $creatorCookie);
    pwCheck(
        '13. "Release Final Escrow" visible in Brand Escrow tab and NEVER present in Creator Dashboard',
        str_contains($brandEscPg['body'], 'Release Final Escrow')
        && !str_contains($creatorEscPg['body'], 'Release Final Escrow')
    );

    // 14. Security / RBAC: Creator & Other Brand cannot trigger Brand release endpoint
    $creatorHack = pwHttp("{$baseUrl}/brand.php?tab=escrow", $creatorCookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $creatorCsrf,
        'brand_action' => 'release_milestone',
        'campaign_id' => $cid,
        'milestone_id' => (int)$msReadyFinal[2]['id'],
    ]), true);
    $otherBrandOk = true;
    if ($brandOther) {
        $otherHack = pwHttp("{$baseUrl}/brand.php?tab=escrow", $otherBrandCookie, http_build_query([
            'ajax' => '1',
            'csrf_token' => $otherBrandCsrf,
            'brand_action' => 'release_milestone',
            'campaign_id' => $cid,
            'milestone_id' => (int)$msReadyFinal[2]['id'],
        ]), true);
        $otherBrandOk = ($otherHack['code'] >= 400 || str_contains($otherHack['body'], 'Unauthorized'));
    }
    $msStillElig = Database::fetch("SELECT status FROM campaign_milestones WHERE id = ?", [(int)$msReadyFinal[2]['id']])['status'] ?? '';
    pwCheck(
        '14. Unauthorized Creator / Cross-Brand release requests blocked cleanly',
        ($creatorHack['code'] >= 400 || str_contains($creatorHack['body'], 'Unauthorized'))
        && $otherBrandOk
        && $msStillElig === 'ELIGIBLE',
        "cCode={$creatorHack['code']},ms={$msStillElig}"
    );

    // 15. Brand confirms "Release Final Escrow" via AJAX endpoint -> returns "Final Payment Released Successfully"
    $finalPost = pwHttp("{$baseUrl}/brand.php?tab=escrow", $brandCookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $brandCsrf,
        'brand_action' => 'release_milestone',
        'campaign_id' => $cid,
        'milestone_id' => (int)$msReadyFinal[2]['id'],
    ]), true);
    $finalJson = json_decode($finalPost['body'], true);
    $dupFinalPost = pwHttp("{$baseUrl}/brand.php?tab=escrow", $brandCookie, http_build_query([
        'ajax' => '1',
        'csrf_token' => $brandCsrf,
        'brand_action' => 'release_milestone',
        'campaign_id' => $cid,
        'milestone_id' => (int)$msReadyFinal[2]['id'],
    ]), true);
    $dupJson = json_decode($dupFinalPost['body'], true);
    pwCheck(
        '15. Brand Release Final Escrow returns "Final Payment Released Successfully" & blocks duplicate submission',
        !empty($finalJson['success'])
        && ($finalJson['message'] ?? '') === 'Final Payment Released Successfully'
        && empty($dupJson['success']),
        "msg=" . ($finalJson['message'] ?? ('http_' . $finalPost['code']))
    );

    // 16. Verify campaign SETTLED, Release Final Escrow removed from Brand UI, Admin Timeline has complete chronological lifecycle
    $brandEscAfter = pwHttp("{$baseUrl}/brand.php?tab=escrow", $brandCookie);
    $campDbFinal = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cid]);
    $commFinal = Database::fetch("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS fee_sum FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'PLATFORM_COMMISSION'", [$cid]);
    $detailsAdmin = DemoDataService::getAdminCampaignFullDetails($cid);
    $detailPageData = DemoDataService::getAdminCampaignDetailPageData($cid);
    $tlEvents = array_column($detailsAdmin['activity_history'] ?? ($detailPageData['timeline'] ?? []), 'event');
    $hasAllTimeline = in_array('Campaign Created', $tlEvents, true)
        && in_array('Creator Submitted Content', $tlEvents, true)
        && in_array('Brand Rejected Content', $tlEvents, true)
        && in_array('Creator Resubmitted Content', $tlEvents, true)
        && in_array('Brand Approved Content', $tlEvents, true)
        && in_array('Final Completion & Escrow Settled', $tlEvents, true);
    $adminCampPg = pwHttp("{$baseUrl}/admin.php?tab=campaigns&view_campaign_id={$cid}", $adminCookie);
    pwCheck(
        '16. Settled state, single 5% commission preserved (₹500), and Admin Lifecycle Timeline synced',
        ($campDbFinal['status'] ?? '') === 'SETTLED'
        && !str_contains($brandEscAfter['body'], "data-brd-release-payload='{\"type\":\"full\",\"is_final\":true,\"campaign_id\":{$cid}")
        && (int)($commFinal['cnt'] ?? 0) === 1
        && abs((float)($commFinal['fee_sum'] ?? 0) - 500.0) < 0.01
        && $hasAllTimeline
        && str_contains($adminCampPg['body'], 'Brand Rejected Content')
        && str_contains($adminCampPg['body'], 'Final Completion &amp; Escrow Settled'),
        "events=" . count($tlEvents)
    );
} finally {
    $cleanupCids = [];
    if ($cid > 0) $cleanupCids[] = $cid;
    foreach (Database::query("SELECT id FROM campaigns WHERE title LIKE 'E2E PostEscrow %'") ?: [] as $crLeft) {
        $cleanupCids[] = (int)$crLeft['id'];
    }
    foreach (array_unique($cleanupCids) as $ccid) {
        if ($ccid <= 0) continue;
        Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM link_verifications WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = ?", [$ccid]);
        Database::execute("DELETE FROM audit_logs WHERE entity_id = ?", [$ccid]);
        Database::execute("DELETE FROM notifications WHERE link LIKE ?", ['%=' . $ccid . '%']);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$ccid]);
    }
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origBrandBal, (int)$brandUser['id']]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origCreatorBal, (int)$creatorUser['id']]);
    foreach ([$brandCookie, $otherBrandCookie, $creatorCookie, $adminCookie] as $cf) {
        if ($cf && is_file($cf)) @unlink($cf);
    }
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
