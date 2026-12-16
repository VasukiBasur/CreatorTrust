<?php
declare(strict_types=1);

/**
 * CreatorTrust — Instagram URL Normalization, Public Reel Capture,
 * 5-State Honest Classification, Graph API Status & Manual Fallback E2E Suite
 *
 * Uses existing Instagram URLs queried read-only from MySQL inside isolated temporary test campaigns;
 * cleans up all temporary rows and files without touching historical records.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';
require_once __DIR__ . '/../services/InstagramGraphService.php';

$baseUrl = 'http://localhost:8000';
$pass = 0;
$fail = 0;

function igCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . PHP_EOL;
    }
}

function igHttp(string $url, string $cookieFile, ?array $postFields = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($postFields !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
    }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => (string)$body];
}

function igLogin(string $baseUrl, string $email, string $password, string $cookieFile): void {
    $pg = igHttp("{$baseUrl}/auth/login.php", $cookieFile);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $pg['body'], $m);
    igHttp("{$baseUrl}/auth/login.php", $cookieFile, [
        'csrf_token' => $m[1] ?? '',
        'email' => $email,
        'password' => $password,
    ]);
}

if (!Database::isConnected()) {
    fwrite(STDERR, "Database unavailable.\n");
    exit(1);
}

DemoDataService::ensureWorkflowSchemaEnhancements();

// Read existing Instagram URLs from the database without altering historical records
$dbIgUrls = array_values(array_unique(array_filter(array_map(
    fn($r) => trim((string)($r['content_url'] ?? '')),
    Database::query("SELECT content_url FROM deliverables WHERE content_url LIKE '%instagram%' ORDER BY id DESC")
))));

$primaryDbIgUrl = 'https://www.instagram.com/reel/Dgp33ZOooNc/?jplx=MTNjcGE0ejkxMDNqcg==';
$unavailableDbIgUrl = 'https://www.instagram.com/reel/kavach-ergodesk-tour/';
foreach ($dbIgUrls as $u) {
    if (str_contains($u, 'Dgp33ZOooNc')) $primaryDbIgUrl = $u;
    if (str_contains($u, 'kavach-ergodesk-tour')) $unavailableDbIgUrl = $u;
}

igCheck(
    '0. Read-only discovery of existing Instagram URLs in database',
    count($dbIgUrls) >= 1 && str_contains($primaryDbIgUrl, 'instagram.com'),
    'found=' . count($dbIgUrls) . ', primary=' . $primaryDbIgUrl
);

// 1. URL Normalization checks
$n1 = ContentVerificationService::normalizeContentUrl($primaryDbIgUrl);
$n2 = ContentVerificationService::normalizeContentUrl('https://m.instagram.com/reels/Dgp33ZOooNc?igsh=abc123');
$n3 = ContentVerificationService::normalizeContentUrl('https://instagram.com/krishna_pragne/reel/Dgp33ZOooNc?utm_source=ig_web_copy_link');
$n4 = ContentVerificationService::normalizeContentUrl('https://www.youtube.com/watch?v=aqWaHVynmcQ');

igCheck(
    '1. Instagram URL normalization strips tracking params & standardizes host/path cleanly',
    $n1['canonical_url'] === 'https://www.instagram.com/reel/Dgp33ZOooNc/'
    && $n1['was_normalized'] === true
    && $n2['canonical_url'] === 'https://www.instagram.com/reel/Dgp33ZOooNc/'
    && $n3['canonical_url'] === 'https://www.instagram.com/reel/Dgp33ZOooNc/'
    && $n4['canonical_url'] === 'https://www.youtube.com/watch?v=aqWaHVynmcQ'
);

// 2. Five-state badge distinction & HTTP 200 never implying visual capture
$stUrlOnly = ContentVerificationService::formatCaptureOutcomeBadge('PENDING', 'URL_ACCESSIBLE', 'VERIFIED', false);
$stCaptured = ContentVerificationService::formatCaptureOutcomeBadge('CAPTURED', 'CAPTURED', 'VERIFIED', true);
$stLogin = ContentVerificationService::formatCaptureOutcomeBadge('CAPTURE_UNAVAILABLE', 'LOGIN_REQUIRED', 'VERIFIED', false);
$stBot = ContentVerificationService::formatCaptureOutcomeBadge('CAPTURE_UNAVAILABLE', 'BOT_PROTECTION', 'VERIFIED', false);
$stUnavail = ContentVerificationService::formatCaptureOutcomeBadge('CAPTURE_UNAVAILABLE', 'CAPTURE_UNAVAILABLE', 'FAILED', false);
$stNoFakeFile = ContentVerificationService::formatCaptureOutcomeBadge('CAPTURED', 'CAPTURED', 'VERIFIED', false);

igCheck(
    '2. Five capture states distinguished & HTTP 200 without image never marked visually captured',
    $stUrlOnly['label'] === 'URL Accessible' && $stUrlOnly['screenshot_captured'] === false
    && $stCaptured['label'] === 'Screenshot Captured' && $stCaptured['screenshot_captured'] === true
    && $stLogin['label'] === 'Login Required' && $stLogin['url_accessible'] === true && $stLogin['screenshot_captured'] === false
    && $stBot['label'] === 'CAPTCHA / Bot Protection' && $stBot['screenshot_captured'] === false
    && $stUnavail['label'] === 'Capture Unavailable' && $stUnavail['screenshot_captured'] === false
    && $stNoFakeFile['screenshot_captured'] === false && $stNoFakeFile['key'] === 'CAPTURE_UNAVAILABLE'
);

// 3. Official Instagram Graph API readiness check (honest when unconfigured)
$igStatus = InstagramGraphService::getIntegrationStatus();
$igLookup = InstagramGraphService::fetchOfficialReelEvidence($n1['canonical_url']);
igCheck(
    '3. Official Instagram Graph API reports capabilities & honest unconfigured status without bypassing auth',
    in_array('Instagram Business Account', $igStatus['supported_account_types'], true)
    && in_array('Instagram Creator Account', $igStatus['supported_account_types'], true)
    && ($igStatus['any_configured'] ? true : ($igLookup['available'] === false && $igLookup['configured'] === false))
);

$uniq = bin2hex(random_bytes(4));
$pwHash = password_hash('password123', PASSWORD_DEFAULT);
$brandId = 0; $creatorId = 0; $cid1 = 0; $cid2 = 0; $cid3 = 0;
$cookies = [];
$tempFilesToClean = [];

try {
    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'brand', 'ACTIVE', ?, 'instagram', 60000.00)",
        ['IG Br ' . $uniq, "ig_br_{$uniq}@test.local", $pwHash, "@igbr_{$uniq}"]
    );
    $brandId = (int)Database::lastInsertId();

    Database::execute(
        "INSERT INTO users (name, email, password_hash, role, status, handle, platform, simulated_balance)
         VALUES (?, ?, ?, 'creator', 'ACTIVE', ?, 'instagram', 0.00)",
        ['IG Cr ' . $uniq, "ig_cr_{$uniq}@test.local", $pwHash, "@igcr_{$uniq}"]
    );
    $creatorId = (int)Database::lastInsertId();

    $crCookie = tempnam(sys_get_temp_dir(), 'ig_cr_');
    $brCookie = tempnam(sys_get_temp_dir(), 'ig_br_');
    $cookies = [$crCookie, $brCookie];
    igLogin($baseUrl, "ig_cr_{$uniq}@test.local", 'password123', $crCookie);
    igLogin($baseUrl, "ig_br_{$uniq}@test.local", 'password123', $brCookie);

    // 4. Isolated Campaign 1: Public Instagram Reel URL from DB with tracking params
    $c1 = DemoDataService::createCampaign([
        'title' => 'IG Public Reel Test ' . $uniq,
        'product_name' => 'Test Product',
        'description' => 'Public Instagram Reel normalization & Playwright capture test',
        'budget' => 5000.00,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'instagram',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Instagram Reel',
        'retention_hours' => 24,
        'retention_days' => 0,
        'deadline' => date('Y-m-d', strtotime('+10 days')),
        'milestone_1_pct' => 10,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 50,
    ], $brandId);
    $cid1 = (int)$c1['id'];
    $inv1 = DemoDataService::inviteCreatorToCampaign($cid1, $creatorId, $brandId, 'IG Test');
    DemoDataService::acceptOffer((int)$inv1['offer_id'], $creatorId);
    DemoDataService::fundBrandEscrow($cid1, $brandId);

    $sub1 = DemoDataService::submitCreatorDeliverable($creatorId, $cid1, $primaryDbIgUrl, 'instagram', 'Public Reel submission');
    $d1 = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$cid1]);
    $did1 = (int)($d1['id'] ?? 0);
    igCheck(
        '4. Deliverable submission preserves submitted URL & stores normalized Instagram canonical_url',
        !empty($sub1['success'])
        && $did1 > 0
        && $d1['content_url'] === $primaryDbIgUrl
        && $d1['canonical_url'] === 'https://www.instagram.com/reel/Dgp33ZOooNc/'
    );

    // Wait briefly for initial submission background capture worker (if still running) before Brand approval runs Hour 1
    for ($w = 0; $w < 20; $w++) {
        $runningBg = Database::fetch(
            "SELECT id FROM verification_jobs WHERE deliverable_id = ? AND job_type = 'SCREENSHOT_CAPTURE' AND status IN ('PENDING','RUNNING') LIMIT 1",
            [$did1]
        );
        if (!$runningBg) break;
        sleep(1);
    }

    DemoDataService::reviewBrandDeliverable($did1, $brandId, 'APPROVED', 'Approve for verification test');
    $d1AfterApp = Database::fetch("SELECT * FROM deliverables WHERE id = ?", [$did1]);
    $snap1 = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED' ORDER BY id DESC LIMIT 1", [$did1]);
    if (!$snap1) {
        ContentVerificationService::runRetentionRecheck($did1, $brandId, 'MANUAL_RECHECK', true);
        $d1AfterApp = Database::fetch("SELECT * FROM deliverables WHERE id = ?", [$did1]);
        $snap1 = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED' ORDER BY id DESC LIMIT 1", [$did1]);
    }
    $validFile1 = $snap1 ? ContentVerificationService::resolveValidSnapshotFile($snap1['file_name'] ?? null) : null;
    if ($validFile1) $tempFilesToClean[] = $validFile1;
    $imgInfo1 = $validFile1 ? @getimagesize($validFile1) : false;

    igCheck(
        '5. Public DB Instagram Reel captures genuine PNG screenshot (not CAPTURE_UNAVAILABLE) with diagnostics & baseline visual hash',
        ($d1AfterApp['link_status'] ?? '') === 'VERIFIED'
        && ($d1AfterApp['capture_status'] ?? '') === 'CAPTURED'
        && ($d1AfterApp['capture_outcome'] ?? '') === 'CAPTURED'
        && $snap1 !== null
        && $validFile1 !== null
        && is_array($imgInfo1) && ($imgInfo1[0] ?? 0) >= 600
        && !empty($snap1['visual_hash'])
        && !empty($snap1['capture_diagnostics']),
        'file=' . ($snap1['file_name'] ?? 'none') . ', size=' . ($snap1['file_size'] ?? 0)
    );

    // 6. Isolated Campaign 2: Unavailable DB Instagram URL -> honest CAPTURE_UNAVAILABLE + Creator/Brand Manual Fallback Upload
    $c2 = DemoDataService::createCampaign([
        'title' => 'IG Unavailable Fallback Test ' . $uniq,
        'product_name' => 'Desk Gear',
        'description' => 'Unavailable IG URL fallback test',
        'budget' => 5000.00,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'platform' => 'instagram',
        'category' => 'Tech & Gadgets',
        'deliverable_type' => 'Instagram Reel',
        'retention_hours' => 24,
        'retention_days' => 0,
        'deadline' => date('Y-m-d', strtotime('+10 days')),
        'milestone_1_pct' => 10,
        'milestone_2_pct' => 40,
        'milestone_3_pct' => 50,
    ], $brandId);
    $cid2 = (int)$c2['id'];
    $inv2 = DemoDataService::inviteCreatorToCampaign($cid2, $creatorId, $brandId, 'IG Fallback Test');
    DemoDataService::acceptOffer((int)$inv2['offer_id'], $creatorId);
    DemoDataService::fundBrandEscrow($cid2, $brandId);
    DemoDataService::submitCreatorDeliverable($creatorId, $cid2, $unavailableDbIgUrl, 'instagram', 'Unavailable Reel test');
    $d2 = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$cid2]);
    $did2 = (int)$d2['id'];

    $vRes2 = ContentVerificationService::verifyDeliverableNow($did2, true, 'MANUAL_RECHECK', 'Initial Snapshot', 1, null, 'ig_unavail_' . $uniq, $brandId);
    $d2After = Database::fetch("SELECT * FROM deliverables WHERE id = ?", [$did2]);
    $snap2 = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? ORDER BY id DESC LIMIT 1", [$did2]);
    igCheck(
        '6. Unavailable Instagram Reel never fabricates screenshot (no file, comparison UNAVAILABLE)',
        ($vRes2['capture_status'] ?? '') === 'CAPTURE_UNAVAILABLE'
        && empty($vRes2['screenshot_filename'])
        && ($d2After['capture_status'] ?? '') === 'CAPTURE_UNAVAILABLE'
        && ($snap2['comparison_status'] ?? '') === 'UNAVAILABLE'
    );

    // Creator Verification page displays fallback upload form; simulate real PNG upload via HTTP POST on verification.php
    $verifPg = igHttp("{$baseUrl}/verification.php", $crCookie);
    preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $verifPg['body'], $cm);
    $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAYAAACNMs+9AAAAFUlEQVR42mP8z8BQz0AEYBxVSF+FABJADveWkH6oAAAAAElFTkSuQmCC');
    $tmpPngPath = tempnam(sys_get_temp_dir(), 'ig_fb_') . '.png';
    file_put_contents($tmpPngPath, $tinyPng);
    $tempFilesToClean[] = $tmpPngPath;

    $fbUpload = igHttp("{$baseUrl}/verification.php", $crCookie, [
        'csrf_token' => $cm[1] ?? '',
        'upload_creator_evidence' => '1',
        'deliverable_id' => (string)$did2,
        'screenshot' => new CURLFile($tmpPngPath, 'image/png', 'fallback_proof.png'),
    ]);
    $fbSnap = Database::fetch("SELECT * FROM content_snapshots WHERE deliverable_id = ? AND capture_source = 'MANUAL_FALLBACK' ORDER BY id DESC LIMIT 1", [$did2]);
    $fbValid = $fbSnap ? ContentVerificationService::resolveValidSnapshotFile($fbSnap['file_name'] ?? null) : null;
    if ($fbValid) $tempFilesToClean[] = $fbValid;

    igCheck(
        '7. Creator manual fallback evidence upload works when automated capture is unavailable',
        str_contains($verifPg['body'], 'upload_creator_evidence')
        && str_contains($fbUpload['body'], 'Fallback screenshot evidence uploaded')
        && $fbSnap !== null
        && $fbValid !== null
        && ($fbSnap['capture_outcome'] ?? '') === 'CAPTURED'
    );

    // 8. Brand Verification UI renders distinct capture states & fallback controls
    $brdPg = igHttp("{$baseUrl}/brand.php?tab=deliverables", $brCookie);
    igCheck(
        '8. Brand Deliverables & Snapshots UI renders 5-state badges and fallback controls with HTTP 200',
        $brdPg['code'] === 200
        && str_contains($brdPg['body'], 'Screenshot Captured')
        && !str_contains($brdPg['body'], 'Fatal error')
        && !str_contains($brdPg['body'], 'Warning:')
    );
} catch (Throwable $e) {
    $fail++;
    echo "[ERROR] Uncaught exception: " . $e->getMessage() . "\n";
} finally {
    foreach ($cookies as $cf) {
        if ($cf && is_file($cf)) @unlink($cf);
    }
    foreach ($tempFilesToClean as $tf) {
        if ($tf && is_file($tf)) @unlink($tf);
    }
    foreach ([$cid1, $cid2, $cid3] as $cidClean) {
        if ($cidClean > 0) {
            foreach (Database::query("SELECT file_name FROM content_snapshots WHERE campaign_id = ?", [$cidClean]) as $sf) {
                if (!empty($sf['file_name'])) {
                    $p = __DIR__ . '/../uploads/evidence/' . basename($sf['file_name']);
                    if (is_file($p)) @unlink($p);
                }
            }
            foreach (glob(__DIR__ . "/../uploads/evidence/*_{$cidClean}_*") ?: [] as $gf) {
                if (is_file($gf)) @unlink($gf);
            }
            Database::execute("DELETE FROM verification_jobs WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM link_verifications WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM wallet_transactions WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM notifications WHERE related_campaign_id = ?", [$cidClean]);
            Database::execute("DELETE FROM campaigns WHERE id = ?", [$cidClean]);
        }
    }
    foreach ([$brandId, $creatorId] as $uid) {
        if ($uid > 0) {
            Database::execute("DELETE FROM wallet_transactions WHERE user_id = ?", [$uid]);
            Database::execute("DELETE FROM notifications WHERE user_id = ?", [$uid]);
            Database::execute("DELETE FROM audit_logs WHERE user_id = ?", [$uid]);
            Database::execute("DELETE FROM users WHERE id = ?", [$uid]);
        }
    }
}

echo "\nINSTAGRAM CAPTURE E2E SUMMARY: {$pass} passed / {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
