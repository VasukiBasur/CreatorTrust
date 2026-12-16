<?php
/**
 * CreatorTrust — Verification & Test Suite
 * Validates all functional requirements from the specification.
 */

error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/services/DemoDataService.php';
require_once __DIR__ . '/includes/auth_helper.php';

echo "========================================================\n";
echo " CREATORTRUST — COMPREHENSIVE AUTOMATED TEST SUITE\n";
echo " Timestamp: " . date('Y-m-d H:i:s') . "\n";
echo "========================================================\n\n";

$testsPassed = 0;
$testsFailed = 0;

function assertTest(string $description, bool $condition, string $detail = '') {
    global $testsPassed, $testsFailed;
    if ($condition) {
        $testsPassed++;
        echo " [PASS] " . $description . "\n";
    } else {
        $testsFailed++;
        echo " [FAIL] " . $description . " — " . $detail . "\n";
    }
}

// 1. Database Connectivity & Fallback Test
$isDbLive = Database::isConnected();
echo "[INFO] Database Live Connection: " . ($isDbLive ? "Connected to MySQL" : "Fallback Simulation Mode") . "\n";
assertTest("Database Handler reports connection status cleanly without crashing", true);

// 2. State & Seed Data Initialization
DemoDataService::initState();
$initialUsers = DemoDataService::getUsers();
assertTest("Initial seed users loaded correctly", count($initialUsers) >= 6);

// 3. Password Hashing & Verification
$demoPassword = 'password123';
$testHash = password_hash($demoPassword, PASSWORD_BCRYPT);
assertTest("Bcrypt password_hash() generation succeeds", !empty($testHash));
assertTest("password_verify() correctly validates 'password123'", password_verify($demoPassword, $testHash));
assertTest("password_verify() rejects incorrect password 'wrongpass'", !password_verify('wrongpass', $testHash));

// 4. Duplicate Email Registration Prevention
$existingEmail = 'techpulse@brand.io';
$existing = DemoDataService::getUserByEmail($existingEmail);
assertTest("Lookup existing email 'techpulse@brand.io' succeeds", !empty($existing));

$duplicateAttempt = DemoDataService::getUserByEmail('TECHPULSE@BRAND.IO'); // Case insensitive check
assertTest("Case-insensitive duplicate email detection succeeds", !empty($duplicateAttempt));

// 5. User Registration (Brand and Creator)
$uniqueEmail = 'newcreator_' . time() . '@test.io';
$newUser = DemoDataService::createUser([
    'name' => 'Elena Rostova',
    'email' => $uniqueEmail,
    'password' => 'secret1234',
    'role' => 'creator',
    'platform' => 'youtube',
    'handle' => '@elenatech',
]);
assertTest("New creator user registered successfully with ID " . ($newUser['id'] ?? 0), !empty($newUser['id']));
assertTest("New user has hashed password (not plain-text)", !empty($newUser['password_hash']) && $newUser['password_hash'] !== 'secret1234');
assertTest("New user password verifies with password_verify()", password_verify('secret1234', $newUser['password_hash']));

// 6. Authentication & Session Helper
Auth::login($newUser);
assertTest("Auth::check() returns true after login", Auth::check());
assertTest("Auth::user() returns registered user data", Auth::user()['email'] === $uniqueEmail);
assertTest("Auth::role() matches 'creator'", Auth::role() === 'creator');
assertTest("Auth::hasRole('creator') returns true", Auth::hasRole('creator'));

Auth::logout();
assertTest("Auth::check() returns false after Auth::logout()", !Auth::check());
assertTest("Auth::user() returns null after logout", Auth::user() === null);

// 7. CSRF Security Tokens & Indian Rupee Formatting
$token1 = Auth::csrfToken();
assertTest("CSRF Token generated with 64 hex characters", strlen($token1) === 64);
assertTest("CSRF Token validates true with correct token", Auth::validateCsrf($token1));
assertTest("CSRF Token rejects invalid token string", !Auth::validateCsrf('invalid_token_xyz'));

// Indian Currency Formatter Tests
assertTest("formatINR(45000) formats to ₹45,000.00", formatINR(45000) === '₹45,000.00');
assertTest("formatINR(150000) formats to ₹1,50,000.00 (Lakhs grouping)", formatINR(150000) === '₹1,50,000.00');
assertTest("formatINR(10000000) formats to ₹1,00,00,000.00 (Crores grouping)", formatINR(10000000) === '₹1,00,00,000.00');

// 8. Campaign Creation & Simulated Escrow Funding
$brandUser = DemoDataService::getUserByEmail('techpulse@brand.io');
Auth::login($brandUser);

$newCamp = DemoDataService::createCampaign([
    'title' => 'Kavach Wireless Mic — Audio Integration',
    'description' => 'Dedicated audio quality showcase.',
    'budget' => 45000.00,
    'platform' => 'youtube',
    'deliverable_type' => '30s Mid-roll Integration',
    'retention_hours' => 24,
    'deadline' => date('Y-m-d', strtotime('+10 days')),
    'creator_id' => 4, // Aarav Sharma
], $brandUser['id']);

assertTest("Campaign created with ID " . ($newCamp['id'] ?? 0), !empty($newCamp['id']));
assertTest("Campaign status initialized to OFFERED or DRAFT", in_array($newCamp['status'], ['OFFERED', 'DRAFT']));

// Check Escrow Ledger for new deposit
$escrowTxs = DemoDataService::getEscrowTransactions($newCamp['id']);
assertTest("Simulated escrow deposit record created in ledger", !empty($escrowTxs));
assertTest("Simulated escrow status is HELD", ($escrowTxs[0]['status'] ?? '') === 'HELD');
assertTest("Simulated escrow amount equals budget (₹45,000.00)", (float)($escrowTxs[0]['amount'] ?? 0) === 45000.00);

// 9. Deliverable Submission & SSRF Protection
$validUrl = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
$config = require __DIR__ . '/config/config.php';
$allowedHosts = $config['verification']['allowed_hosts'];

$parsed = parse_url($validUrl);
assertTest("Valid URL scheme is https", ($parsed['scheme'] ?? '') === 'https');
assertTest("Valid URL host 'www.youtube.com' is in SSRF allowlist", in_array($parsed['host'] ?? '', $allowedHosts));

$badUrl = 'http://169.254.169.254/latest/meta-data/';
$badParsed = parse_url($badUrl);
assertTest("SSRF attack URL host '169.254.169.254' rejected by allowlist", !in_array($badParsed['host'] ?? '', $allowedHosts));

// Submit deliverable
$deliverableCheck = DemoDataService::submitDeliverable($newCamp['id'], $validUrl, 4);
assertTest("Deliverable submitted and initial Hour 1 probe registered", !empty($deliverableCheck));
$campAfterSubmit = DemoDataService::getCampaignById($newCamp['id']);
assertTest("Campaign status updated to VERIFYING", $campAfterSubmit['status'] === 'VERIFYING');

// 10. Accelerated Retention Verification
$accelerated = DemoDataService::runAcceleratedVerification($newCamp['id']);
assertTest("Accelerated retention verification succeeds", $accelerated);
$campAfterRetention = DemoDataService::getCampaignById($newCamp['id']);
assertTest("Campaign status updated to READY_FOR_RELEASE", $campAfterRetention['status'] === 'READY_FOR_RELEASE');
assertTest("Retention checks count is 3/3 passed", (int)$campAfterRetention['verified_checks'] === 3);

// 11. Escrow Release Payout Settlement
$creatorBefore = DemoDataService::getUserById(4);
$creatorBalBefore = (float)$creatorBefore['simulated_balance'];

$released = DemoDataService::releaseEscrow($newCamp['id'], $brandUser['id']);
assertTest("Escrow release action executed successfully", $released);

$campSettled = DemoDataService::getCampaignById($newCamp['id']);
assertTest("Campaign status transitioned to SETTLED", $campSettled['status'] === 'SETTLED');

$creatorAfter = DemoDataService::getUserById(4);
$creatorBalAfter = (float)$creatorAfter['simulated_balance'];
assertTest("Creator simulated balance credited with payout (₹45,000.00)", ($creatorBalAfter - $creatorBalBefore) === 45000.00);

// 12. Escrow Refund Simulation
$campToRefund = DemoDataService::createCampaign([
    'title' => 'Test Refund Campaign',
    'budget' => 15000.00,
    'deadline' => date('Y-m-d', strtotime('+5 days')),
], $brandUser['id']);

$refunded = DemoDataService::refundEscrow($campToRefund['id'], $brandUser['id'], 'Creator cancelled');
assertTest("Simulated escrow refund executed successfully", $refunded);
$campRefunded = DemoDataService::getCampaignById($campToRefund['id']);
assertTest("Campaign status marked CANCELLED after refund", $campRefunded['status'] === 'CANCELLED');

// 13. Dispute Resolution
$disputes = DemoDataService::getDisputes();
assertTest("Dispute records exist in system", !empty($disputes));
$dispId = $disputes[0]['id'];
$resolved = DemoDataService::resolveDispute($dispId, 'RESOLVED_CREATOR', 'Admin verified proof of delivery', 1);
assertTest("Admin dispute resolution executes and updates status", $resolved);

// 14. Notifications & Unread Tracking
$notifs = DemoDataService::getNotifications(4);
assertTest("Notifications generated for creator", !empty($notifs));
DemoDataService::markAllNotificationsRead(4);
$unreadCount = count(array_filter(DemoDataService::getNotifications(4), fn($n) => empty($n['is_read'])));
assertTest("markAllNotificationsRead() sets all notifications to read (unread=0)", $unreadCount === 0);

// 15. User Profile Update
$updateSuccess = DemoDataService::updateUser(4, [
    'name' => 'Aarav Sharma (Verified Creator)',
    'bio' => 'Senior tech reviewer and mechanical keyboard builder.'
]);
assertTest("User profile update succeeds", $updateSuccess);
$updatedAarav = DemoDataService::getUserById(4);
assertTest("Updated user name persists", $updatedAarav['name'] === 'Aarav Sharma (Verified Creator)');

echo "\n========================================================\n";
echo " TEST SUMMARY: {$testsPassed} PASSED, {$testsFailed} FAILED\n";
echo "========================================================\n";

if ($testsFailed === 0) {
    echo " ALL AUTOMATED UNIT & INTEGRATION TESTS COMPLETED SUCCESSFULLY!\n";
    exit(0);
} else {
    echo " SOME TESTS FAILED.\n";
    exit(1);
}

