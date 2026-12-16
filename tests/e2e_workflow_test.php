<?php
/**
 * CreatorTrust — End-to-End Collaboration Workflow Verification Script
 * Validates complete 12-step Admin-to-Brand-to-Creator workflow against live MySQL.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

echo "=================================================================\n";
echo "  CREATORTRUST — COMPLETE WORKFLOW VERIFICATION TEST SUITE\n";
echo "=================================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(string $description, bool $condition, ?string $extra = null): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo " [PASS] {$description}" . ($extra ? " ({$extra})" : "") . "\n";
    } else {
        $failCount++;
        echo " [FAIL] {$description}" . ($extra ? " ({$extra})" : "") . "\n";
    }
}

// 0. Verify Database Connection
assertTest("0. Database connection to MySQL active", Database::isConnected());
if (!Database::isConnected()) {
    echo "Fatal: MySQL connection is not active. Stopping tests.\n";
    exit(1);
}

// Ensure test users exist: Admin (1), Brand (2), Creator (4), Creator 2 (5)
$adminUser = DemoDataService::getUserById(1);
$brandUser = DemoDataService::getUserById(2);
$creatorUser = DemoDataService::getUserById(4);
$creatorUser2 = DemoDataService::getUserById(5);

assertTest("0.1 Platform users present in database", $adminUser && $brandUser && $creatorUser && $creatorUser2);

// STEP 1: Brand creates a campaign
$testTitle = "E2E Test Campaign " . time();
$createdCampaign = DemoDataService::createCampaign([
    'title' => $testTitle,
    'description' => 'Comprehensive integration review for wireless headphones.',
    'requirements' => 'Minimum 60-second dedicated segment in main video.',
    'category' => 'Tech & Gadgets',
    'follower_range' => '50K - 200K (Mid-Tier)',
    'budget' => 35000.00,
    'platform' => 'youtube',
    'deliverable_type' => '60s Dedicated Review',
    'retention_hours' => 24,
    'deadline' => date('Y-m-d', strtotime('+10 days')),
    'creator_id' => null, // Open to all creators
], (int)$brandUser['id']);

$testCampId = (int)$createdCampaign['id'];
$initialRow = Database::fetch("SELECT * FROM campaigns WHERE id = ?", [$testCampId]);
assertTest(
    "1. Brand creates campaign -> status is PENDING_APPROVAL",
    $initialRow && $initialRow['status'] === 'PENDING_APPROVAL',
    "Status: {$initialRow['status']}, ID: {$testCampId}"
);

// Verify escrow was pre-funded and held
$heldTx = Database::fetch("SELECT * FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD'", [$testCampId]);
assertTest(
    "1.1 Simulated escrow ledger pre-funded with status HELD",
    $heldTx && (float)$heldTx['amount'] === 35000.00,
    "Ref: " . ($heldTx['reference_code'] ?? 'N/A')
);

// Verify admin notified
$adminNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND title LIKE '%Pending Approval%' ORDER BY id DESC LIMIT 1", [(int)$adminUser['id']]);
assertTest("1.2 Platform admin notified of pending campaign", $adminNotif !== false);

// STEP 2: Admin approves the campaign
$approved = DemoDataService::approveCampaign($testCampId, (int)$adminUser['id'], "Approved for verified tech creators.");
$approvedRow = Database::fetch("SELECT * FROM campaigns WHERE id = ?", [$testCampId]);
assertTest(
    "2. Admin approves campaign -> status transitions to APPROVED",
    $approved && $approvedRow['status'] === 'APPROVED' && empty($approvedRow['selected_creator_id']),
    "Status: {$approvedRow['status']}"
);

// STEP 3: Creator views available opportunities
$availableList = DemoDataService::getCampaigns(['available_for_creators' => true]);
$foundInAvailable = false;
foreach ($availableList as $ac) {
    if ((int)$ac['id'] === $testCampId) {
        $foundInAvailable = true;
        break;
    }
}
assertTest(
    "3. Creator can discover approved campaign in Available Opportunities",
    $foundInAvailable,
    "Found among " . count($availableList) . " available campaigns"
);

// STEP 4: Creator applies to the campaign
$appResult = DemoDataService::applyToCampaign($testCampId, (int)$creatorUser['id'], "I love tech gear and have 185K subscribers!", 35000.00);
$offerRow = Database::fetch("SELECT * FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? AND offer_type = 'APPLICATION'", [$testCampId, (int)$creatorUser['id']]);
assertTest(
    "4. Creator submits application -> recorded with offer_type APPLICATION",
    $appResult['success'] && $offerRow && $offerRow['status'] === 'PENDING',
    "Offer ID: " . ($offerRow['id'] ?? 'N/A')
);

// STEP 4.1: Duplicate application prevention
$dupResult = DemoDataService::applyToCampaign($testCampId, (int)$creatorUser['id'], "Second pitch try", 35000.00);
assertTest(
    "4.1 Duplicate application by same creator is rejected",
    $dupResult['success'] === false,
    "Error: " . ($dupResult['error'] ?? 'None')
);

// STEP 4.2: Another creator applies as well
$appResult2 = DemoDataService::applyToCampaign($testCampId, (int)$creatorUser2['id'], "Desk aesthetics vlogger application", 32000.00);
assertTest("4.2 Second creator can submit competing application", $appResult2['success']);

// STEP 5: Brand accepts creator's application
$offerIdToAccept = (int)$offerRow['id'];
$acceptResult = DemoDataService::acceptApplication($offerIdToAccept, (int)$brandUser['id']);
$campAfterAccept = Database::fetch("SELECT * FROM campaigns WHERE id = ?", [$testCampId]);
$acceptedOffer = Database::fetch("SELECT * FROM campaign_offers WHERE id = ?", [$offerIdToAccept]);
$secondOffer = Database::fetch("SELECT * FROM campaign_offers WHERE campaign_id = ? AND creator_id = ?", [$testCampId, (int)$creatorUser2['id']]);

assertTest(
    "5. Brand accepts application -> campaign moves to FUNDS_HELD & creator assigned",
    $acceptResult['success'] && $campAfterAccept['status'] === 'FUNDS_HELD' && (int)$campAfterAccept['selected_creator_id'] === (int)$creatorUser['id'],
    "Campaign status: {$campAfterAccept['status']}, Selected creator: {$campAfterAccept['selected_creator_id']}"
);
assertTest(
    "5.1 Accepted offer status is ACCEPTED",
    $acceptedOffer && $acceptedOffer['status'] === 'ACCEPTED'
);
assertTest(
    "5.2 Other competing applications automatically marked REJECTED",
    $secondOffer && $secondOffer['status'] === 'REJECTED'
);

// STEP 6: Creator submits deliverable URL
$testUrl = "https://www.youtube.com/watch?v=dQw4w9WgXcQ";
$subLog = DemoDataService::submitDeliverable($testCampId, $testUrl, (int)$creatorUser['id']);
$campAfterSubmit = Database::fetch("SELECT * FROM campaigns WHERE id = ?", [$testCampId]);
$delRow = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ?", [$testCampId]);
assertTest(
    "6. Creator submits content URL -> status is VERIFYING and initial probe verified",
    $campAfterSubmit['status'] === 'VERIFYING' && $delRow && $delRow['content_url'] === $testUrl && (int)$delRow['current_check_count'] >= 1,
    "Check count: " . ($delRow['current_check_count'] ?? 0)
);

// STEP 7: Run retention verification to completion
$accResult = DemoDataService::runAcceleratedVerification($testCampId);
$campAfterVerify = Database::fetch("SELECT * FROM campaigns WHERE id = ?", [$testCampId]);
$delAfterVerify = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ?", [$testCampId]);
assertTest(
    "7. Retention verification passes -> status is READY_FOR_RELEASE",
    $accResult && $campAfterVerify['status'] === 'READY_FOR_RELEASE' && (int)$delAfterVerify['current_check_count'] === 3,
    "Status: {$campAfterVerify['status']}, Checks: {$delAfterVerify['current_check_count']}/3"
);

// STEP 8: Release escrow payout
$creatorBalBefore = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorUser['id']])['simulated_balance'];
$relResult = DemoDataService::releaseEscrow($testCampId, (int)$brandUser['id']);
$campAfterRelease = Database::fetch("SELECT * FROM campaigns WHERE id = ?", [$testCampId]);
$creatorBalAfter = (float)Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [(int)$creatorUser['id']])['simulated_balance'];
$releaseTx = Database::fetch("SELECT * FROM escrow_transactions WHERE campaign_id = ? AND transaction_type = 'RELEASE_SIMULATED'", [$testCampId]);

assertTest(
    "8. Escrow release -> campaign status is SETTLED & creator wallet credited",
    $relResult && $campAfterRelease['status'] === 'SETTLED' && abs(($creatorBalAfter - $creatorBalBefore) - 35000.00) < 0.01,
    "Status: {$campAfterRelease['status']}, Credited: ₹" . number_format($creatorBalAfter - $creatorBalBefore, 2)
);
assertTest(
    "8.1 Release transaction logged with RELEASE_SIMULATED",
    $releaseTx !== false && (float)$releaseTx['amount'] === 35000.00,
    "Ref: " . ($releaseTx['reference_code'] ?? 'N/A')
);

// STEP 9: Dispute management workflow
$dispCampaign = DemoDataService::createCampaign([
    'title' => 'Dispute Test Campaign ' . time(),
    'description' => 'Test campaign for dispute resolution mediation.',
    'budget' => 20000.00,
    'platform' => 'instagram',
    'deliverable_type' => 'Instagram Reel',
    'retention_hours' => 24,
    'deadline' => date('Y-m-d', strtotime('+7 days')),
    'creator_id' => (int)$creatorUser['id'],
], (int)$brandUser['id']);
$dispCampId = (int)$dispCampaign['id'];
DemoDataService::approveCampaign($dispCampId, (int)$adminUser['id']);
// Set status to FUNDS_HELD
Database::execute("UPDATE campaigns SET status = 'FUNDS_HELD' WHERE id = ?", [$dispCampId]);

// Brand raises dispute
$disputeRes = DemoDataService::raiseDispute($dispCampId, (int)$brandUser['id'], 'Deliverable Missing Required Talking Points', 'Creator did not mention discount code in video.');
$dispRow = Database::fetch("SELECT * FROM disputes WHERE id = ?", [(int)$disputeRes['dispute_id']]);
$campInDispute = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$dispCampId]);

assertTest(
    "9. Party raises dispute -> dispute record created & campaign status REVIEW_REQUIRED",
    $disputeRes['success'] && $dispRow && $dispRow['status'] === 'OPEN' && $campInDispute['status'] === 'REVIEW_REQUIRED',
    "Dispute ID: " . ($dispRow['id'] ?? 'N/A')
);

// Admin resolves dispute in creator's favor
$resolveRes = DemoDataService::resolveDispute((int)$disputeRes['dispute_id'], 'RESOLVED_CREATOR', 'Content metadata confirmed talking points were present in pinned comment.', (int)$adminUser['id']);
$dispAfterResolve = Database::fetch("SELECT * FROM disputes WHERE id = ?", [(int)$disputeRes['dispute_id']]);
$campAfterResolve = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$dispCampId]);

assertTest(
    "9.1 Admin resolves dispute -> resolution saved and escrow settled",
    $resolveRes && $dispAfterResolve['status'] === 'RESOLVED_CREATOR' && $campAfterResolve['status'] === 'SETTLED',
    "Dispute status: {$dispAfterResolve['status']}, Campaign status: {$campAfterResolve['status']}"
);

// STEP 10: Account suspension & reactivation
DemoDataService::updateUserStatus((int)$creatorUser2['id'], 'SUSPENDED', 'Compliance risk check', (int)$adminUser['id']);
$suspendedUser = DemoDataService::getUserById((int)$creatorUser2['id']);
assertTest(
    "10. Admin suspends account -> status is SUSPENDED",
    $suspendedUser && $suspendedUser['status'] === 'SUSPENDED',
    "User ID: {$creatorUser2['id']}"
);

DemoDataService::updateUserStatus((int)$creatorUser2['id'], 'ACTIVE', 'Reactivated after verification', (int)$adminUser['id']);
$reactivatedUser = DemoDataService::getUserById((int)$creatorUser2['id']);
assertTest(
    "10.1 Admin reactivates account -> status is ACTIVE",
    $reactivatedUser && $reactivatedUser['status'] === 'ACTIVE',
    "User ID: {$creatorUser2['id']}"
);

// STEP 11: Audit trail and notifications persistence
$notificationsCount = (int)Database::fetch("SELECT COUNT(*) AS c FROM notifications")['c'];
$auditLogsCount = (int)Database::fetch("SELECT COUNT(*) AS c FROM audit_logs")['c'];
assertTest(
    "11. Notifications and Audit Logs persisted in MySQL",
    $notificationsCount > 10 && $auditLogsCount > 10,
    "Notifications: {$notificationsCount}, Audit Logs: {$auditLogsCount}"
);

// STEP 12: HTTP Endpoints verification
$endpoints = [
    '/' => 200,
    '/index.php' => 200,
    '/auth/login.php' => 200,
    '/auth/register.php' => 200,
    '/campaigns/index.php' => 200,
    '/campaigns/view.php?id=1' => 200,
    '/campaigns/offers.php' => 200,
    '/escrow.php' => 200,
    '/verification.php' => 200,
    '/admin.php' => 200,
    '/notifications.php' => 200,
];

echo "\n--- HTTP Endpoints Health Check (Local Dev Server) ---\n";
$allHttpOk = true;
foreach ($endpoints as $uri => $expectedCode) {
    $url = "http://localhost:8000" . $uri;
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_NOBODY, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 3);
    curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $isOk = ($httpCode === $expectedCode || ($httpCode >= 200 && $httpCode < 400));
    if (!$isOk) $allHttpOk = false;
    echo " " . ($isOk ? "[OK]" : "[FAIL]") . " {$uri} -> HTTP {$httpCode}\n";
}
assertTest("12. All key platform endpoints render successfully", $allHttpOk);

echo "\n=================================================================\n";
echo "  TEST SUMMARY: {$passCount} PASSED, {$failCount} FAILED\n";
echo "=================================================================\n";
exit($failCount > 0 ? 1 : 0);

