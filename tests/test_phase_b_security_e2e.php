<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

/**
 * CreatorTrust — Phase B Targeted Security Regression Suite
 * Verifies all 8 Phase B security fixes cleanly using isolated temporary test records.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/WalletBankService.php';

$BASE = 'http://127.0.0.1:8000';
$passed = 0;
$failed = 0;

function pbOk(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

function pbHttp(string $url, ?string $cookieFile = null, ?array $post = null, array $headers = [], bool $follow = false): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => $follow,
    ]);
    if ($cookieFile) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrLen = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if ($raw === false) {
        return ['code' => 0, 'headers' => '', 'body' => ''];
    }
    return ['code' => $code, 'headers' => substr($raw, 0, $hdrLen), 'body' => substr($raw, $hdrLen)];
}

function pbCsrf(string $html): string {
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/i', $html, $m)) return $m[1];
    if (preg_match('/ADM_CSRF_TOKEN\s*=\s*"([^"]+)"/i', $html, $m)) return $m[1];
    return '';
}

function pbLogin(string $base, string $email, string $pass, string $cookieFile): array {
    $g = pbHttp("{$base}/auth/login.php", $cookieFile);
    $csrf = pbCsrf($g['body']);
    return pbHttp("{$base}/auth/login.php", $cookieFile, [
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $pass,
    ]);
}

$pdo = Database::getConnection();
if (!$pdo) {
    fwrite(STDERR, "MySQL connection failed.\n");
    exit(1);
}

$tag = time() . '_' . rand(100, 999);
$tmpUsers = [];
$tmpNotifs = [];
$tmpCookies = [];

try {
    $hash = password_hash('SecAudit#2026!', PASSWORD_BCRYPT);
    $ins = $pdo->prepare("INSERT INTO users (name, email, password_hash, role, platform, handle, simulated_balance, status, created_at) VALUES (?, ?, ?, ?, 'youtube', ?, 0, 'ACTIVE', NOW())");
    $ins->execute(["PB Creator A {$tag}", "pb_ca_{$tag}@test.local", $hash, 'creator', "@pbca_{$tag}"]);
    $caId = (int)$pdo->lastInsertId(); $tmpUsers[] = $caId;

    $ins->execute(["PB Creator B {$tag}", "pb_cb_{$tag}@test.local", $hash, 'creator', "@pbcb_{$tag}"]);
    $cbId = (int)$pdo->lastInsertId(); $tmpUsers[] = $cbId;

    $ins->execute(["PB Admin {$tag}", "pb_adm_{$tag}@test.local", $hash, 'admin', "@pbadm_{$tag}"]);
    $admId = (int)$pdo->lastInsertId(); $tmpUsers[] = $admId;

    $cA = tempnam(sys_get_temp_dir(), 'pb_ca_'); $tmpCookies[] = $cA;
    $cB = tempnam(sys_get_temp_dir(), 'pb_cb_'); $tmpCookies[] = $cB;
    $cAdm = tempnam(sys_get_temp_dir(), 'pb_adm_'); $tmpCookies[] = $cAdm;
    $cAnon = tempnam(sys_get_temp_dir(), 'pb_an_'); $tmpCookies[] = $cAnon;

    // 1. Notification mark-as-read IDOR (service + HTTP)
    $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, is_read, created_at) VALUES (?, ?, ?, 'system', 0, NOW())")
        ->execute([$cbId, "Private B {$tag}", "Secret content"]);
    $notifB = (int)$pdo->lastInsertId();
    $tmpNotifs[] = $notifB;

    pbOk('1a. Service blocks markNotificationRead without matching owner', !DemoDataService::markNotificationRead($notifB, $caId) && !DemoDataService::markNotificationRead($notifB, 0));

    $loginA = pbLogin($BASE, "pb_ca_{$tag}@test.local", 'SecAudit#2026!', $cA);
    pbLogin($BASE, "pb_cb_{$tag}@test.local", 'SecAudit#2026!', $cB);
    pbLogin($BASE, "pb_adm_{$tag}@test.local", 'SecAudit#2026!', $cAdm);

    $npA = pbHttp("{$BASE}/notifications.php", $cA);
    $csrfA = pbCsrf($npA['body']);
    $idorHttp = pbHttp("{$BASE}/notifications.php", $cA, [
        'csrf_token' => $csrfA,
        'mark_read_id' => (string)$notifB,
        'ajax' => '1',
    ]);
    $rowB = $pdo->query("SELECT is_read FROM notifications WHERE id = {$notifB}")->fetchColumn();
    pbOk('1b. HTTP POST notifications.php blocks Creator A marking Creator B notification read (403 & unchanged)', $idorHttp['code'] === 403 && (int)$rowB === 0, "code={$idorHttp['code']}, is_read={$rowB}");

    $npB = pbHttp("{$BASE}/notifications.php", $cB);
    $csrfB = pbCsrf($npB['body']);
    $ownHttp = pbHttp("{$BASE}/notifications.php", $cB, [
        'csrf_token' => $csrfB,
        'mark_read_id' => (string)$notifB,
        'ajax' => '1',
    ]);
    $rowBOwn = $pdo->query("SELECT is_read FROM notifications WHERE id = {$notifB}")->fetchColumn();
    pbOk('1c. Owning Creator B marks own notification read cleanly (200 & is_read=1)', $ownHttp['code'] === 200 && (int)$rowBOwn === 1);

    // 2. settings.php Admin authorization
    $setGetCreator = pbHttp("{$BASE}/settings.php", $cA);
    pbOk('2a. Creator settings.php hides Admin reset_data & save_settings controls', $setGetCreator['code'] === 200 && strpos($setGetCreator['body'], 'name="reset_data"') === false && strpos($setGetCreator['body'], 'name="save_settings"') === false);

    $setCsrfCreator = pbCsrf($setGetCreator['body']);
    $setPostReset = pbHttp("{$BASE}/settings.php", $cA, ['csrf_token' => $setCsrfCreator, 'reset_data' => '1']);
    $setPostSave = pbHttp("{$BASE}/settings.php", $cA, ['csrf_token' => $setCsrfCreator, 'save_settings' => '1']);
    pbOk('2b. Creator POST reset_data & save_settings blocked with HTTP 403', $setPostReset['code'] === 403 && $setPostSave['code'] === 403, "reset={$setPostReset['code']}, save={$setPostSave['code']}");

    $setGetAdm = pbHttp("{$BASE}/settings.php", $cAdm);
    $setCsrfAdm = pbCsrf($setGetAdm['body']);
    $setPostAdm = pbHttp("{$BASE}/settings.php", $cAdm, ['csrf_token' => $setCsrfAdm, 'save_settings' => '1']);
    pbOk('2c. Admin accesses settings.php & saves settings cleanly (200)', $setGetAdm['code'] === 200 && strpos($setGetAdm['body'], 'name="reset_data"') !== false && $setPostAdm['code'] === 200);

    // 3. login.php password leak removed
    $badLogin = pbLogin($BASE, "pb_ca_{$tag}@test.local", 'WrongPass!', $cAnon);
    pbOk('3. Login wrong-password error does not disclose password123', stripos($badLogin['body'], 'password123') === false && stripos($badLogin['body'], 'Incorrect password') !== false);

    // 4. auth_helper.php cookie flags & lifetime
    $hasHttpOnly = (bool)preg_match('/Set-Cookie:\s*PHPSESSID=[^\r\n]*httponly/i', $loginA['headers']);
    $hasSameSite = (bool)preg_match('/Set-Cookie:\s*PHPSESSID=[^\r\n]*samesite=lax/i', $loginA['headers']);
    pbOk('4a. Session cookie sets HttpOnly & SameSite=Lax', $hasHttpOnly && $hasSameSite);
    pbOk('4b. PHP session.gc_maxlifetime wired to configured 86400', (int)ini_get('session.gc_maxlifetime') === 86400);

    // 5. admin.php unsafe innerHTML sinks eliminated
    $admSrc = file_get_contents(__DIR__ . '/../admin.php') ?: '';
    $noRawErrorSink = strpos($admSrc, "bodyEl.innerHTML = '<div style=\"padding:12px 0;color:#B91C1C;font-size:0.86rem;\">' + errTxt") === false
        && strpos($admSrc, "bodyEl.innerHTML = '<div class=\"adm-flash error\">' + ((res.d && res.d.error)") === false;
    $usesSafeHelpers = strpos($admSrc, 'function admEscHtml(') !== false
        && strpos($admSrc, 'function admSafeUrl(') !== false
        && strpos($admSrc, 'admEscHtml(c.category') !== false
        && strpos($admSrc, 'admSafeUrl(d.content_url') !== false;
    pbOk('5. admin.php eliminates unsafe innerHTML error/field sinks with admEscHtml & admSafeUrl', $noRawErrorSink && $usesSafeHelpers);

    // 6. config.php & database.php no hardcoded passwords + fail safe if DB_PASS unset
    $cfgSrc = file_get_contents(__DIR__ . '/../config/config.php') ?: '';
    $dbSrc = file_get_contents(__DIR__ . '/../config/database.php') ?: '';
    $noHardcodedDbPass = strpos($cfgSrc, 'root@123') === false && strpos($dbSrc, 'root@123') === false && strpos($dbSrc, "'root'") === false;
    $tmpProbeDb = tempnam(sys_get_temp_dir(), 'pb_db_');
    file_put_contents($tmpProbeDb, '<?php putenv("APP_ENV=production"); putenv("DB_PASS="); require "c:/Users/Admin/OneDrive/Project/CollabVault/config/database.php"; echo Database::isConnected() ? "CONN" : "FAIL_SAFE";');
    $probeDbProd = shell_exec('php ' . escapeshellarg($tmpProbeDb));
    @unlink($tmpProbeDb);
    pbOk('6. config/database remove hardcoded fallback passwords & fail closed in production without DB_PASS', $noHardcodedDbPass && trim((string)$probeDbProd) === 'FAIL_SAFE', trim((string)$probeDbProd));

    // 7. WalletBankService.php env key + consistency + fail-closed when key absent
    $wbSrc = file_get_contents(__DIR__ . '/../services/WalletBankService.php') ?: '';
    $enc1 = WalletBankService::encryptAccountNumber('123456789012');
    $h1 = WalletBankService::hashAccountNumber($caId, '123456789012');
    $h2 = WalletBankService::hashAccountNumber($caId, '123456789012');
    $noStaticKey = strpos($wbSrc, 'CreatorTrust_BankVault_2026') === false;
    $tmpProbeKey = tempnam(sys_get_temp_dir(), 'pb_key_');
    file_put_contents($tmpProbeKey, '<?php putenv("BANK_ENCRYPTION_KEY=invalid"); putenv("APP_ENCRYPTION_KEY=invalid"); require "c:/Users/Admin/OneDrive/Project/CollabVault/services/WalletBankService.php"; try { WalletBankService::encryptAccountNumber("123456789012"); echo "ERR_NONE"; } catch (RuntimeException $e) { echo "REJECTED"; }');
    $missingKeyRes = shell_exec('php ' . escapeshellarg($tmpProbeKey));
    @unlink($tmpProbeKey);
    pbOk('7. WalletBankService uses deterministic env key (no static fallback, no per-request random key, rejects invalid/missing key)', $noStaticKey && str_starts_with($enc1, 'v1:') && $h1 === $h2 && trim((string)$missingKeyRes) === 'REJECTED', trim((string)$missingKeyRes));

    // 8. BASE_URL rejects spoofed HTTP_HOST header
    $spoofed = pbHttp("{$BASE}/auth/login.php", null, null, ['Host: evil.attacker.com']);
    pbOk('8. Spoofed Host header evil.attacker.com is rejected from BASE_URL links', stripos($spoofed['body'], 'evil.attacker.com') === false && $spoofed['code'] === 200);

    echo "\nPHASE_B_SECURITY_SUMMARY: {$passed} passed / {$failed} failed\n";
} finally {
    if (!empty($tmpNotifs)) {
        $in = implode(',', array_map('intval', $tmpNotifs));
        $pdo->exec("DELETE FROM notifications WHERE id IN ({$in})");
    }
    if (!empty($tmpUsers)) {
        $in = implode(',', array_map('intval', $tmpUsers));
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM audit_logs WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM users WHERE id IN ({$in})");
    }
    foreach ($tmpCookies as $cf) {
        if (file_exists($cf)) @unlink($cf);
    }
}
exit($failed > 0 ? 1 : 0);
