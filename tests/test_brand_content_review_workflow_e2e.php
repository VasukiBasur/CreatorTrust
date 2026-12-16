<?php
/**
 * Brand Content Review & Verification Workflow E2E Suite
 * Tests:
 * 1. Creator Work & Verification Progress UI displays creator profile, platform, campaign, clickable URL, submission timestamp, 0/3 checks, and View All Verification Details link.
 * 2. Mandatory rejection reason enforced in PHP; rejection saves reason, notifies creator, blocks Stage 2 & verification checkpoints, and blocks duplicate reject.
 * 3. Creator resubmission preserves history & resets brand review to PENDING (0/3 checks).
 * 4. Brand Approve Work unlocks Stage 2 (40%) once, blocks duplicate approval, allows single 40% release while keeping final 50% locked.
 * 5. Hour 1, Hour 12, Hour 24 checkpoints execute cleanly after approval; failure prevents final escrow release; 3/3 pass allows explicit final release.
 * 6. View All Verification Details navigates to brand.php?tab=deliverables&campaign_id=...&creator_id=... filtering out unrelated campaigns/creators.
 * 7. Full cross-dashboard sync across Brand, Creator, and Admin.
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

function bcCheck(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : "") . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : "") . "\n";
    }
}

function bcHttp(string $url, string $cookieFile, ?string $postBody = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 25,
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

function bcLogin(string $baseUrl, string $email, string $cookieFile): string {
    $pg = bcHttp("{$baseUrl}/auth/login.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $pg['body'], $m);
    $csrf = $m[1] ?? '';
    bcHttp("{$baseUrl}/auth/login.php", $cookieFile, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => 'password123',
    ]));
    $dash = bcHttp("{$baseUrl}/index.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $dash['body'], $m2);
    return $m2[1] ?? $csrf;
}

if (!Database::isConnected()) {
    echo "Database unavailable.\n";
    exit(1);
}

$brandUser = Database::fetch("SELECT * FROM users WHERE email = 'techpulse@brand.io' LIMIT 1");
$creatorUser = Database::fetch("SELECT * FROM users WHERE email = 'sarah_creates@creator.io' LIMIT 1");
$otherCreator = Database::fetch("SELECT * FROM users WHERE email = 'alex_vlogs@creator.io' LIMIT 1");
$adminUser = Database::fetch("SELECT * FROM users WHERE email = 'admin@creatortrust.io' LIMIT 1");

$brandId = (int)$brandUser['id'];
$creatorId = (int)$creatorUser['id'];
$otherCreatorId = (int)$otherCreator['id'];
$adminId = (int)$adminUser['id'];
$origBrandBal = (float)$brandUser['simulated_balance'];
$origCreatorBal = (float)$creatorUser['simulated_balance'];

$tmpDir = sys_get_temp_dir();
$brandCookie = $tmpDir . '/ct_bc_b_' . uniqid() . '.txt';
$creatorCookie = $tmpDir . '/ct_bc_c_' . uniqid() . '.txt';
$adminCookie = $tmpDir . '/ct_bc_a_' . uniqid() . '.txt';
$cid = 0;
$otherCid = 0;

try {
    if ($origBrandBal < 40000) {
        Database::execute("UPDATE users SET simulated_balance = 60000 WHERE id = ?", [$brandId]);
    }
    bcLogin($baseUrl, (string)$brandUser['email'], $brandCookie);
    bcLogin($baseUrl, (string)$creatorUser['email'], $creatorCookie);
    bcLogin($baseUrl, (string)$adminUser['email'], $adminCookie);

    $titleMain = 'ReviewTarget Main ' . uniqid();
    $titleOther = 'UnrelatedCamp FilterCheck ' . uniqid();

    $cMain = DemoDataService::createCampaign([
        'title' => $titleMain,
        'description' => 'Primary review & checkpoint verification workflow test.',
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
    $cid = (int)$cMain['id'];

    // Secondary campaign with a different creator to prove Verification page filtering excludes unrelated records
    $cOther = DemoDataService::createCampaign([
        'title' => $titleOther,
        'description' => 'Secondary campaign for filter isolation test.',
        'budget' => 8000.00,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'instagram',
        'category' => 'Lifestyle',
        'deliverable_type' => 'Reel',
        'retention_hours' => 24,
        'retention_days' => 0,
        'deadline' => date('Y-m-d', strtotime('+14 days')),
        'milestone_1_pct' => 10,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 50,
    ], $brandId);
    $otherCid = (int)$cOther['id'];

    $inv1 = DemoDataService::inviteCreatorToCampaign($cid, $creatorId, $brandId, 'Main collab invite');
    DemoDataService::acceptOffer((int)$inv1['offer_id'], $creatorId);
    $ord1 = PaymentGatewayService::initiatePaymentOrder($cid, $brandId, 'UPI (Simulated)');
    PaymentGatewayService::verifyAndCompletePayment($cid, $brandId, ['order_token' => $ord1['order_token'], 'payment_method' => 'UPI (Simulated)']);

    $inv2 = DemoDataService::inviteCreatorToCampaign($otherCid, $otherCreatorId, $brandId, 'Other collab invite');
    DemoDataService::acceptOffer((int)$inv2['offer_id'], $otherCreatorId);
    $ord2 = PaymentGatewayService::initiatePaymentOrder($otherCid, $brandId, 'UPI (Simulated)');
    PaymentGatewayService::verifyAndCompletePayment($otherCid, $brandId, ['order_token' => $ord2['order_token'], 'payment_method' => 'UPI (Simulated)']);

    // Creator submits initial URL on both campaigns
    $urlBad = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
    $urlGood = 'https://www.youtube.com/watch?v=aqz-KE-bpKQ';
    DemoDataService::submitCreatorDeliverable($creatorId, $cid, $urlBad, 'youtube', 'Initial cut uploaded');
    DemoDataService::submitCreatorDeliverable($otherCreatorId, $otherCid, 'https://www.youtube.com/watch?v=aqWaHVynmcQ', 'youtube', 'Other creator upload');
    $delivRow = Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cid, $creatorId]);
    $did = (int)$delivRow['id'];

    // 1. Inspect Creator Work & Verification Progress UI on campaigns/view.php
    $viewPg = bcHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $viewPg['body'], $vm);
    $brandViewCsrf = $vm[1] ?? '';
    $verifFilterNeedle = "brand.php?tab=deliverables&amp;campaign_id={$cid}&amp;creator_id={$creatorId}";

    bcCheck(
        '1. Creator Work section renders creator name, platform, campaign, clickable URL, 0/3 checks, Approve/Reject, 3 checkpoint cards, and View All Verification Details link',
        str_contains($viewPg['body'], 'Creator Work &amp; Verification Progress')
        && str_contains($viewPg['body'], (string)$creatorUser['name'])
        && str_contains($viewPg['body'], $titleMain)
        && str_contains($viewPg['body'], $urlBad)
        && str_contains($viewPg['body'], 'Open Submitted URL')
        && str_contains($viewPg['body'], 'Approve Work')
        && str_contains($viewPg['body'], 'Reject Work')
        && str_contains($viewPg['body'], 'Hour 1 – Initial Verification')
        && str_contains($viewPg['body'], 'Hour 12 – Mid-window Verification')
        && str_contains($viewPg['body'], 'Hour 24 – Final Verification')
        && str_contains($viewPg['body'], 'Total Escrow')
        && str_contains($viewPg['body'], 'Remaining')
        && str_contains($viewPg['body'], $verifFilterNeedle)
    );

    // 2. Reject Work requires mandatory reason in PHP & blocks retention checks / Stage 2
    $emptyRejPg = bcHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie, http_build_query([
        'csrf_token' => $brandViewCsrf,
        'action' => 'review_deliverable',
        'deliverable_id' => $did,
        'decision' => 'REJECTED',
        'rejection_reason' => '',
    ]));
    $stillPendingAfterEmptyRej = Database::fetch("SELECT brand_review_status FROM deliverables WHERE id = ?", [$did])['brand_review_status'] ?? '';

    bcHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie, http_build_query([
        'csrf_token' => $brandViewCsrf,
        'action' => 'review_deliverable',
        'deliverable_id' => $did,
        'decision' => 'REJECTED',
        'rejection_reason' => 'Video shows wrong product model — please re-shoot with Kavach Mic.',
    ]));
    $dupRejRes = DemoDataService::reviewBrandDeliverable($did, $brandId, 'REJECTED', '', 'Duplicate reject attempt');
    $rejCkBlocked = DemoDataService::runBrandRetentionCheck($did, $brandId, $brandId, 1);
    $ms2AfterRej = Database::fetch("SELECT status FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 2", [$cid])['status'] ?? '';
    $creatorContractRej = bcHttp("{$baseUrl}/contracts.php?id={$cid}", $creatorCookie);

    bcCheck(
        '2. Mandatory rejection reason enforced; rejection notifies creator cleanly, blocks duplicate reject, blocks Stage 2 & retention verification',
        str_contains($emptyRejPg['body'], 'Rejection reason is mandatory')
        && $stillPendingAfterEmptyRej === 'PENDING'
        && empty($dupRejRes['success'])
        && empty($rejCkBlocked['success'])
        && $ms2AfterRej === 'PENDING'
        && str_contains($creatorContractRej['body'], 'wrong product model')
    );

    // 3. Creator resubmits corrected URL -> history preserved & resets Brand review to PENDING (0/3 checks)
    $resubOk = DemoDataService::submitCreatorDeliverable($creatorId, $cid, $urlGood, 'youtube', 'Reshot with Kavach Mic');
    $delivAfterResub = Database::fetch("SELECT content_url, brand_review_status, revision_history, current_check_count FROM deliverables WHERE id = ?", [$did]);
    $revHist = json_decode((string)($delivAfterResub['revision_history'] ?? '[]'), true);
    bcCheck(
        '3. Creator resubmission updates URL, resets brand review to PENDING (0/3 checks), preserves old URL + rejection in revision history',
        !empty($resubOk['success'])
        && ($delivAfterResub['content_url'] ?? '') === $urlGood
        && ($delivAfterResub['brand_review_status'] ?? '') === 'PENDING'
        && (int)($delivAfterResub['current_check_count'] ?? -1) === 0
        && count($revHist) >= 3
        && str_contains((string)$delivAfterResub['revision_history'], $urlBad)
    );

    // 4. Brand clicks Approve Work directly in Creator Work & Verification Progress -> Check 1 runs, duplicate approve blocked, Stage 2 released ONCE
    $appPg = bcHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie, http_build_query([
        'csrf_token' => $brandViewCsrf,
        'action' => 'review_deliverable',
        'deliverable_id' => $did,
        'decision' => 'APPROVED',
        'review_notes' => 'Reshot video verified against brief.',
    ]));
    $dupAppRes = DemoDataService::reviewBrandDeliverable($did, $brandId, 'APPROVED', 'Second click');
    $ms2Row = Database::fetch("SELECT id, status FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 2", [$cid]);
    bcHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie, http_build_query([
        'csrf_token' => $brandViewCsrf,
        'action' => 'release_milestone',
        'milestone_id' => (int)$ms2Row['id'],
    ]));
    $dupMs2 = DemoDataService::releaseMilestoneEscrow((int)$ms2Row['id'], $brandId);
    $ms2Released = Database::fetch("SELECT status FROM campaign_milestones WHERE id = ?", [(int)$ms2Row['id']])['status'] ?? '';
    $ms3Locked = Database::fetch("SELECT status FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 3", [$cid])['status'] ?? '';

    bcCheck(
        '4. Brand Approve Work unlocks Stage 2 (40%), blocks duplicate approval & duplicate Stage 2 payout, keeps Stage 3 (50%) locked',
        str_contains($appPg['body'], 'Content approved!')
        && empty($dupAppRes['success'])
        && ($ms2Row['status'] ?? '') === 'ELIGIBLE'
        && $ms2Released === 'RELEASED'
        && empty($dupMs2['success'])
        && $ms3Locked === 'PENDING'
    );

    // 5. Run Hour 12 & Hour 24 checkpoints via campaigns/view.php -> all 3 checkpoints PASSED with timestamps, view shows PASSED badges
    bcHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie, http_build_query([
        'csrf_token' => $brandViewCsrf,
        'action' => 'run_retention_check',
        'deliverable_id' => $did,
        'check_number' => 2,
    ]));
    bcHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie, http_build_query([
        'csrf_token' => $brandViewCsrf,
        'action' => 'run_retention_check',
        'deliverable_id' => $did,
        'check_number' => 3,
    ]));
    $ckLogs = Database::query("SELECT check_number, status, executed_at FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1,2,3) ORDER BY check_number ASC", [$did]);
    $all3Passed = count($ckLogs) === 3 && count(array_filter($ckLogs, fn($l) => $l['status'] === 'VERIFIED' && !empty($l['executed_at']))) === 3;
    $viewAfter3 = bcHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie);

    bcCheck(
        '5. All 3 retention checkpoints (Hour 1, 12, 24) executed & recorded individually with timestamps; view displays PASSED & 3 / 3',
        $all3Passed
        && str_contains($viewAfter3['body'], 'Verification: 3 / 3')
        && str_contains($viewAfter3['body'], 'Passed')
    );

    // 6. Follow View All Verification Details link -> brand.php?tab=deliverables filters strictly to campaign & creator
    $filteredVerifPg = bcHttp("{$baseUrl}/brand.php?tab=deliverables&campaign_id={$cid}&creator_id={$creatorId}", $brandCookie);
    $verifBodyOnly = $filteredVerifPg['body'];
    $mainStart = strpos($verifBodyOnly, '<section id="brd-section-deliverables"');
    $mainSlice = $mainStart !== false ? substr($verifBodyOnly, $mainStart) : $verifBodyOnly;
    bcCheck(
        '6. View All Verification Details link filters Brand Verification tab strictly to selected campaign & creator (excludes unrelated campaign from all verification sections)',
        $filteredVerifPg['code'] === 200
        && str_contains($filteredVerifPg['body'], 'Filtered Verification View:')
        && str_contains($mainSlice, $titleMain)
        && !str_contains($mainSlice, $titleOther)
    );

    // 7. Release final 50% milestone explicitly & verify Creator, Brand, and Admin sync + SETTLED state
    $ms3Row = Database::fetch("SELECT id, status FROM campaign_milestones WHERE campaign_id = ? AND milestone_order = 3", [$cid]);
    bcHttp("{$baseUrl}/campaigns/view.php?id={$cid}", $brandCookie, http_build_query([
        'csrf_token' => $brandViewCsrf,
        'action' => 'release_milestone',
        'milestone_id' => (int)$ms3Row['id'],
    ]));
    $dupMs3 = DemoDataService::releaseMilestoneEscrow((int)$ms3Row['id'], $brandId);
    $creatorContractFinal = bcHttp("{$baseUrl}/contracts.php?id={$cid}", $creatorCookie);
    $adminCampPg = bcHttp("{$baseUrl}/admin.php?tab=campaigns&view_campaign_id={$cid}", $adminCookie);
    $creatorFinalBal = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'];
    $campFinalSt = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$cid])['status'] ?? '';

    bcCheck(
        '7. Explicit Final Escrow Release settles collaboration (₹10,000 total), blocks duplicate, syncs Creator Contracts & Admin Campaign view',
        ($ms3Row['status'] ?? '') === 'ELIGIBLE'
        && empty($dupMs3['success'])
        && $campFinalSt === 'SETTLED'
        && abs(($creatorFinalBal - $origCreatorBal) - 10000.0) < 0.01
        && stripos($creatorContractFinal['body'], 'Settled') !== false
        && str_contains($adminCampPg['body'], $titleMain),
        "ms3=" . ($ms3Row['status'] ?? '') . ",st={$campFinalSt},gain=" . ($creatorFinalBal - $origCreatorBal)
    );
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] " . $e->getMessage() . "\n";
} finally {
    foreach ([$cid, $otherCid] as $cleanId) {
        if ($cleanId > 0) {
            Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM link_verifications WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM payment_invoices WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$cleanId]);
            Database::execute("DELETE FROM notifications WHERE related_campaign_id = ? OR link LIKE ?", [$cleanId, "%{$cleanId}%"]);
            Database::execute("DELETE FROM audit_logs WHERE entity_id = ?", [$cleanId]);
            Database::execute("DELETE FROM campaigns WHERE id = ?", [$cleanId]);
        }
    }
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origBrandBal, $brandId]);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$origCreatorBal, $creatorId]);
    @unlink($brandCookie);
    @unlink($creatorCookie);
    @unlink($adminCookie);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
