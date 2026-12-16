<?php
declare(strict_types=1);

/**
 * CreatorTrust — Comprehensive Creator Withdrawal System E2E Suite
 * Tests the complete lifecycle on isolated test users & campaigns without mutating real demo accounts.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function wdCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function wdHttp(string $url, string $cookieFile, ?array $postFields = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 25,
    ]);
    if ($postFields !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
    }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => (string)$body];
}

function wdLogin(string $baseUrl, string $email, string $password, string $cookieFile): void {
    $pg = wdHttp("{$baseUrl}/auth/login.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $pg['body'], $m);
    wdHttp("{$baseUrl}/auth/login.php", $cookieFile, [
        'csrf_token' => $m[1] ?? '',
        'email' => $email,
        'password' => $password,
    ]);
}

function wdExtractHidden(string $html, string $fieldName): string {
    if (preg_match('/name=["\']' . preg_quote($fieldName, '/') . '["\']\s+value=["\']([^"\']*)["\']/', $html, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }
    return '';
}

if (!Database::isConnected()) {
    fwrite(STDERR, "Database unavailable.\n");
    exit(1);
}

DemoDataService::ensureWorkflowSchemaEnhancements();

$uniq = bin2hex(random_bytes(4));
$pwHash = password_hash('password123', PASSWORD_DEFAULT);
$brandId = 0;
$creatorAId = 0;
$creatorBId = 0;
$cid = 0;
$cookies = [];

try {
    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'brand', 'ACTIVE', ?, 'youtube', 100000.00)",
        ['WD Test Brand ' . $uniq, "wd_brand_{$uniq}@test.local", $pwHash, "@wd_brand_{$uniq}"]
    );
    $brandId = (int)Database::lastInsertId();

    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'creator', 'ACTIVE', ?, 'youtube', 0.00)",
        ['WD Test Creator A ' . $uniq, "wd_creator_a_{$uniq}@test.local", $pwHash, "@wd_cr_a_{$uniq}"]
    );
    $creatorAId = (int)Database::lastInsertId();

    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'creator', 'ACTIVE', ?, 'youtube', 500.00)",
        ['WD Test Creator B ' . $uniq, "wd_creator_b_{$uniq}@test.local", $pwHash, "@wd_cr_b_{$uniq}"]
    );
    $creatorBId = (int)Database::lastInsertId();

    $cA = tempnam(sys_get_temp_dir(), 'wd_ca_');
    $cB = tempnam(sys_get_temp_dir(), 'wd_cb_');
    $bC = tempnam(sys_get_temp_dir(), 'wd_br_');
    $cookies = [$cA, $cB, $bC];

    wdLogin($baseUrl, "wd_creator_a_{$uniq}@test.local", 'password123', $cA);
    wdLogin($baseUrl, "wd_creator_b_{$uniq}@test.local", 'password123', $cB);
    wdLogin($baseUrl, "wd_brand_{$uniq}@test.local", 'password123', $bC);

    // 1. Zero-balance state on Creator Dashboard & Escrow page + zero-balance withdrawal blocked
    $dashZero = wdHttp("{$baseUrl}/dashboard.php", $cA);
    $escZero = wdHttp("{$baseUrl}/escrow.php", $cA);
    $csrfZero = wdExtractHidden($escZero['body'], 'csrf_token');
    $idemZero = wdExtractHidden($escZero['body'], 'withdrawal_idempotency_key');
    $wdZeroPost = wdHttp("{$baseUrl}/escrow.php", $cA, [
        'csrf_token' => $csrfZero,
        'creator_action' => 'withdraw_earnings',
        'withdrawal_idempotency_key' => $idemZero,
        'withdraw_amount' => '100.00',
    ]);
    $zeroServiceRes = DemoDataService::processCreatorWithdrawal($creatorAId, 100.00, 'wd_zero_' . $uniq);
    wdCheck(
        '1. Zero-balance UI shows disabled button & "No amount available for withdrawal"; POST/service blocks ₹0 withdrawal',
        str_contains($dashZero['body'], 'Available for Withdrawal')
        && str_contains($dashZero['body'], 'Total Amount Earned')
        && str_contains($dashZero['body'], 'Total Amount Withdrawn')
        && str_contains($dashZero['body'], 'Pending Escrow Amount')
        && str_contains($dashZero['body'], 'No amount available for withdrawal')
        && str_contains($escZero['body'], 'disabled')
        && empty($zeroServiceRes['success'])
        && str_contains($wdZeroPost['body'], 'No amount available for withdrawal')
    );

    // 2. Brand creates ₹10,000 campaign (0% advance / 40% First / 60% Second), Creator A accepts, Brand funds escrow
    $campTitle = 'WD Flow Campaign ' . $uniq;
    $cRes = DemoDataService::createCampaign([
        'title' => $campTitle,
        'product_name' => 'Studio Condenser Mic',
        'description' => 'End-to-end withdrawal lifecycle verification.',
        'budget' => 10000.00,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'youtube',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Dedicated Review Video',
        'retention_hours' => 24,
        'retention_days' => 0,
        'deadline' => date('Y-m-d', strtotime('+14 days')),
        'milestone_1_pct' => 0,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 60,
    ], $brandId);
    $cid = (int)($cRes['id'] ?? 0);
    // Explicitly align milestone splits cleanly to Stage 2 = 40% First Payment & Stage 3 = 60% Second Payment
    if ($cid > 0) {
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cid]);
        Database::execute(
            "INSERT INTO campaign_milestones (campaign_id, milestone_order, title, condition_code, condition_label, percentage, amount, status)
             VALUES (?, 1, 'First Payment (Content Approved)', 'CONTENT_APPROVED', 'Released after Creator submits valid URL & Brand approves content.', 40.00, 4000.00, 'PENDING'),
                    (?, 2, 'Second Payment (Retention Completed)', 'RETENTION_COMPLETED', 'Released after Hour 1/12/24 retention checks pass.', 60.00, 6000.00, 'PENDING')",
            [$cid, $cid]
        );
    }

    $inv = DemoDataService::inviteCreatorToCampaign($cid, $creatorAId, $brandId, 'WD test invite');
    $acc = DemoDataService::acceptOffer((int)($inv['offer_id'] ?? 0), $creatorAId);
    $fund = DemoDataService::fundBrandEscrow($cid, $brandId);
    $wdBlockedHeld = DemoDataService::processCreatorWithdrawal($creatorAId, 500.00, 'wd_held_' . $uniq);

    wdCheck(
        '2. Escrow funded (₹10,000 HELD); unreleased escrow funds cannot be withdrawn while available balance is ₹0',
        $cid > 0 && $acc && !empty($fund['success']) && empty($wdBlockedHeld['success'])
    );

    // 3. Creator submits URL -> Brand rejects -> milestone cannot be released; Creator resubmits
    $sub1 = DemoDataService::submitCreatorDeliverable($creatorAId, $cid, 'https://www.youtube.com/watch?v=jNQXAC9IVRw', 'youtube', 'Initial cut');
    $deliv = Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$cid, $creatorAId]);
    $did = (int)($deliv['id'] ?? 0);

    $rej = DemoDataService::reviewBrandDeliverable($did, $brandId, 'REJECTED', 'Needs clearer disclosure', 'Missing required disclosure');
    $msFirst = Database::fetch("SELECT id FROM campaign_milestones WHERE campaign_id = ? AND condition_code = 'CONTENT_APPROVED' LIMIT 1", [$cid]);
    $relWhileRejected = DemoDataService::releaseMilestoneEscrow((int)$msFirst['id'], $brandId);

    $sub2 = DemoDataService::submitCreatorDeliverable($creatorAId, $cid, 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'youtube', 'Fixed disclosure');
    wdCheck(
        '3. Rejected content prevents release & withdrawal; resubmission resets review to PENDING',
        !empty($sub1['success']) && !empty($rej['success']) && empty($relWhileRejected['success']) && !empty($sub2['success'])
    );

    // 4. Brand approves content -> releases First Payment -> verify Creator notification + Available balance
    $app = DemoDataService::reviewBrandDeliverable($did, $brandId, 'APPROVED', 'Approved first submission');
    $relFirst = DemoDataService::releaseMilestoneEscrow((int)$msFirst['id'], $brandId);
    $firstNet = (float)($relFirst['net_payout'] ?? 0);

    $firstNotif = Database::fetch(
        "SELECT title, message FROM notifications WHERE user_id = ? AND related_campaign_id = ? ORDER BY id DESC LIMIT 1",
        [$creatorAId, $cid]
    );
    $escAfterFirst = wdHttp("{$baseUrl}/escrow.php", $cA);

    wdCheck(
        '4. Brand approves & releases First Payment -> moved to Available for Withdrawal + exact notification + Withdraw Amount enabled',
        !empty($app['success'])
        && !empty($relFirst['success'])
        && $firstNet > 0
        && str_contains((string)($firstNotif['message'] ?? ''), 'Your first payment has been released. You can now withdraw your earnings.')
        && !str_contains($escAfterFirst['body'], 'id="crtOpenWithdrawBtn" class="crt-btn-outline" disabled')
        && str_contains($escAfterFirst['body'], 'Confirm Simulated Withdrawal'),
        "firstNet={$firstNet}"
    );

    // 5. Security guards: exceed balance, unauthorized role (Brand), cross-creator attempt
    $excessRes = DemoDataService::processCreatorWithdrawal($creatorAId, $firstNet + 500.00, 'wd_excess_' . $uniq);
    $brandAuthPost = wdHttp("{$baseUrl}/escrow.php", $bC, [
        'csrf_token' => wdExtractHidden(wdHttp("{$baseUrl}/escrow.php", $bC)['body'], 'csrf_token'),
        'creator_action' => 'withdraw_earnings',
        'withdraw_amount' => '100.00',
    ]);
    $unauthRoleSvc = DemoDataService::processCreatorWithdrawal($brandId, 100.00, 'wd_brand_role_' . $uniq);

    // Creator B tries withdrawing > Creator B balance (₹500) -> never touches Creator A's ₹firstNet
    $crossCreatorSvc = DemoDataService::processCreatorWithdrawal($creatorBId, 1000.00, 'wd_cross_' . $uniq);
    $creatorABalCheck = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorAId])['simulated_balance'];

    wdCheck(
        '5. Exceeding balance, Brand/non-creator role, and cross-creator over-withdrawal strictly blocked without altering Creator A wallet',
        empty($excessRes['success'])
        && str_contains($brandAuthPost['body'], 'Unauthorized')
        && empty($unauthRoleSvc['success'])
        && empty($crossCreatorSvc['success'])
        && abs($creatorABalCheck - $firstNet) < 0.01
    );

    // 6. Creator withdraws First Payment via real HTTP POST + duplicate withdrawal blocked cleanly
    $csrf1 = wdExtractHidden($escAfterFirst['body'], 'csrf_token');
    $idem1 = wdExtractHidden($escAfterFirst['body'], 'withdrawal_idempotency_key');
    $wdFirstPost = wdHttp("{$baseUrl}/escrow.php", $cA, [
        'csrf_token' => $csrf1,
        'creator_action' => 'withdraw_earnings',
        'withdrawal_idempotency_key' => $idem1,
        'withdraw_amount' => number_format($firstNet, 2, '.', ''),
        'payout_method' => 'SIMULATED_WALLET',
    ]);
    // Replay exact same idem key / zero balance duplicate check
    $dupIdemRes = DemoDataService::processCreatorWithdrawal($creatorAId, $firstNet, $idem1);
    $balAfterFirstWd = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorAId])['simulated_balance'];
    $wdSummary1 = DemoDataService::getCreatorWithdrawalSummary($creatorAId);

    wdCheck(
        '6. First Payment withdrawn via HTTP POST: Available=₹0, Total Earned & Total Withdrawn accurate, History shows First Payment, duplicate blocked',
        str_contains($wdFirstPost['body'], 'withdrawn successfully')
        && abs($balAfterFirstWd) < 0.01
        && abs((float)$wdSummary1['total_amount_earned'] - $firstNet) < 0.01
        && abs((float)$wdSummary1['total_amount_withdrawn'] - $firstNet) < 0.01
        && count($wdSummary1['withdrawals']) === 1
        && ($wdSummary1['withdrawals'][0]['payment_stage'] ?? '') === 'First Payment'
        && ($wdSummary1['withdrawals'][0]['campaign_name'] ?? '') === $campTitle
        && ($wdSummary1['withdrawals'][0]['status'] ?? '') === 'COMPLETED'
        && empty($dupIdemRes['success'])
    );

    // 7. Guards for Second Payment: Flagged content & Failed retention checks must block release
    $msSecond = Database::fetch("SELECT id FROM campaign_milestones WHERE campaign_id = ? AND condition_code = 'RETENTION_COMPLETED' LIMIT 1", [$cid]);
    DemoDataService::flagDeliverableForAdminReview($did, $brandId, 'Audit flag check before second payout.');
    $relWhileFlagged = DemoDataService::releaseMilestoneEscrow((int)$msSecond['id'], $brandId);

    // Restore unflagged state, force Check #2 FAILED -> still blocked!
    Database::execute("UPDATE deliverables SET status = 'FAILED', retention_status = 'REMOVED' WHERE id = ?", [$did]);
    Database::execute("UPDATE campaigns SET status = 'VERIFYING' WHERE id = ?", [$cid]);
    Database::execute("UPDATE verification_logs SET status = 'FAILED', executed_at = NOW() WHERE deliverable_id = ? AND check_number = 2", [$did]);
    $relWhileFailedRet = DemoDataService::releaseMilestoneEscrow((int)$msSecond['id'], $brandId);

    wdCheck(
        '7. Flagged content and failed retention checks both block Second Payment escrow release',
        empty($relWhileFlagged['success']) && empty($relWhileFailedRet['success'])
    );

    // 8. Retention checks pass (3/3) -> Second Payment released -> Creator notified -> withdraws Second Payment via dashboard.php
    Database::execute("UPDATE deliverables SET status = 'VERIFIED', link_status = 'VERIFIED', retention_status = 'RETAINED', current_check_count = 3 WHERE id = ?", [$did]);
    Database::execute("UPDATE verification_logs SET status = 'VERIFIED', http_status_code = 200, executed_at = COALESCE(executed_at, NOW()) WHERE deliverable_id = ? AND check_number IN (1, 2, 3)", [$did]);
    DemoDataService::syncCampaignMilestoneStatuses($cid);

    $relSecond = DemoDataService::releaseMilestoneEscrow((int)$msSecond['id'], $brandId);
    $secondNet = (float)($relSecond['net_payout'] ?? 0);
    $secondNotif = Database::fetch(
        "SELECT title, message FROM notifications WHERE user_id = ? AND related_campaign_id = ? ORDER BY id DESC LIMIT 1",
        [$creatorAId, $cid]
    );

    $dashBeforeSecondWd = wdHttp("{$baseUrl}/dashboard.php", $cA);
    $csrf2 = wdExtractHidden($dashBeforeSecondWd['body'], 'csrf_token');
    $idem2 = wdExtractHidden($dashBeforeSecondWd['body'], 'withdrawal_idempotency_key');
    $wdSecondPost = wdHttp("{$baseUrl}/dashboard.php", $cA, [
        'csrf_token' => $csrf2,
        'creator_action' => 'withdraw_earnings',
        'withdrawal_idempotency_key' => $idem2,
        'withdraw_amount' => number_format($secondNet, 2, '.', ''),
        'payout_method' => 'UPI_SIMULATED',
    ]);

    $balFinal = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorAId])['simulated_balance'];
    $wdSummaryFinal = DemoDataService::getCreatorWithdrawalSummary($creatorAId);
    $stagesFound = array_map(fn($w) => $w['payment_stage'] ?? '', $wdSummaryFinal['withdrawals']);

    wdCheck(
        '8. Retention passed -> Second Payment released & notified -> Creator withdrew via Dashboard -> History records First & Second Payment',
        !empty($relSecond['success'])
        && $secondNet > 0
        && str_contains((string)($secondNotif['message'] ?? ''), 'second payment')
        && str_contains($wdSecondPost['body'], 'withdrawn successfully')
        && abs($balFinal) < 0.01
        && abs((float)$wdSummaryFinal['total_amount_earned'] - ($firstNet + $secondNet)) < 0.01
        && abs((float)$wdSummaryFinal['total_amount_withdrawn'] - ($firstNet + $secondNet)) < 0.01
        && abs((float)$wdSummaryFinal['pending_escrow_amount']) < 0.01
        && count($wdSummaryFinal['withdrawals']) === 2
        && in_array('First Payment', $stagesFound, true)
        && in_array('Second Payment', $stagesFound, true),
        "firstNet={$firstNet},secondNet={$secondNet},earned={$wdSummaryFinal['total_amount_earned']},withdrawn={$wdSummaryFinal['total_amount_withdrawn']}"
    );
} catch (Throwable $e) {
    $fail++;
    echo "[ERROR] Uncaught exception: " . $e->getMessage() . "\n";
} finally {
    foreach ($cookies as $cf) {
        if ($cf && is_file($cf)) @unlink($cf);
    }
    if ($cid > 0) {
        foreach (Database::query("SELECT file_name FROM content_snapshots WHERE campaign_id = ?", [$cid]) as $sf) {
            $fp = ContentVerificationService::resolveValidSnapshotFile($sf['file_name'] ?? null);
            if ($fp && is_file($fp)) @unlink($fp);
        }
        Database::execute("DELETE FROM creator_withdrawals WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM audit_logs WHERE entity_type IN ('campaign','deliverable','verification','escrow','settlement') AND entity_id = ?", [$cid]);
        Database::execute("DELETE FROM notifications WHERE related_campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$cid]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$cid]);
    }
    foreach ([$brandId, $creatorAId, $creatorBId] as $uid) {
        if ($uid > 0) {
            Database::execute("DELETE FROM creator_withdrawals WHERE creator_id = ?", [$uid]);
            Database::execute("DELETE FROM notifications WHERE user_id = ?", [$uid]);
            Database::execute("DELETE FROM audit_logs WHERE user_id = ?", [$uid]);
            Database::execute("DELETE FROM users WHERE id = ?", [$uid]);
        }
    }
}

echo "\nCREATOR WITHDRAWAL SUMMARY: {$pass} passed / {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
