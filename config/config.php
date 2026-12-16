<?php
/**
 * CreatorTrust — Main Application Configuration
 */

if (!defined('CREATOR_TRUST_INIT')) {
    define('CREATOR_TRUST_INIT', true);
}

// Enable output buffering to ensure redirects work seamlessly
if (!ob_get_level()) {
    ob_start();
}

// Global constants
if (!defined('APP_NAME')) define('APP_NAME', 'CreatorTrust');
if (!defined('APP_VERSION')) define('APP_VERSION', '1.0.0');
if (!defined('APP_ROOT')) define('APP_ROOT', dirname(__DIR__));

// Load local environment configuration (.env) once without overwriting real OS env vars
if (!function_exists('ctLoadEnvFile')) {
    function ctLoadEnvFile(string $path): void {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $eqPos));
            if ($key === '' || !preg_match('/^[A-Z0-9_]+$/i', $key)) {
                continue;
            }
            $val = trim(substr($trimmed, $eqPos + 1));
            $len = strlen($val);
            if ($len >= 2 && (($val[0] === '"' && $val[$len - 1] === '"') || ($val[0] === "'" && $val[$len - 1] === "'"))) {
                $val = substr($val, 1, -1);
            }
            if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
            }
        }
    }
}
ctLoadEnvFile(APP_ROOT . '/.env');

$ctEnv = strtolower(trim((string)(getenv('APP_ENV') ?: 'development')));
$ctDebugRaw = getenv('APP_DEBUG');
$ctDebug = $ctDebugRaw !== false ? filter_var((string)$ctDebugRaw, FILTER_VALIDATE_BOOLEAN) : false;
if (!headers_sent()) {
    ini_set('display_errors', $ctDebug ? '1' : '0');
}

// Resolve validated Base URL using APP_URL or strict host allowlist (never trust raw HTTP_HOST)
if (!function_exists('ctResolveSafeBaseUrl')) {
    function ctResolveSafeBaseUrl(string $envMode): string {
        $configuredUrl = trim((string)(getenv('APP_URL') ?: ''));
        if ($configuredUrl !== '') {
            $parsed = parse_url($configuredUrl);
            if (
                is_array($parsed)
                && in_array(strtolower((string)($parsed['scheme'] ?? '')), ['http', 'https'], true)
                && !empty($parsed['host'])
                && filter_var($configuredUrl, FILTER_VALIDATE_URL) !== false
            ) {
                return rtrim($configuredUrl, '/');
            }
            error_log('[CreatorTrust Config Warning] Ignoring invalid APP_URL configuration.');
        }

        $allowedRaw = trim((string)(getenv('APP_ALLOWED_HOSTS') ?: ''));
        if ($allowedRaw !== '') {
            $allowedHosts = array_values(array_filter(array_map(
                static fn($h) => strtolower(trim($h)),
                explode(',', $allowedRaw)
            )));
        } else {
            $allowedHosts = ($envMode === 'production') ? [] : ['localhost', '127.0.0.1', '[::1]'];
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
        $protocol = $isHttps ? 'https://' : 'http://';

        $rawHost = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        $safeHost = '';
        if (
            $rawHost !== ''
            && !preg_match('/[\s\/\\\\@]/', $rawHost)
            && preg_match('/^(\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.-]+)(?::(\d{1,5}))?$/', $rawHost, $hm)
        ) {
            $candidateHost = strtolower($hm[1]);
            $candidatePort = isset($hm[2]) ? (int)$hm[2] : null;
            $portOk = ($candidatePort === null || ($candidatePort >= 1 && $candidatePort <= 65535));
            if ($portOk && in_array($candidateHost, $allowedHosts, true)) {
                $safeHost = $candidateHost . ($candidatePort !== null ? ':' . $candidatePort : '');
            }
        }

        if ($safeHost === '') {
            $fallbackHost = $allowedHosts[0] ?? 'localhost';
            $serverPort = (int)($_SERVER['SERVER_PORT'] ?? 0);
            $portSuffix = ($serverPort > 0 && $serverPort <= 65535 && !in_array($serverPort, [80, 443], true))
                ? ':' . $serverPort
                : '';
            $safeHost = $fallbackHost . $portSuffix;
        }

        $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
        $baseParts = explode('/', trim($scriptDir, '/'));
        $rootSegment = '';
        if (
            !empty($baseParts[0])
            && preg_match('/^[a-zA-Z0-9_-]+$/', $baseParts[0])
            && !in_array($baseParts[0], ['auth', 'campaigns', 'api', 'cli', 'includes', 'docs'], true)
        ) {
            $rootSegment = '/' . $baseParts[0];
        }

        return $protocol . $safeHost . $rootSegment;
    }
}

if (!defined('BASE_URL')) define('BASE_URL', ctResolveSafeBaseUrl($ctEnv));

if (!function_exists('ctIsHttpsRequest')) {
    function ctIsHttpsRequest(): bool {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        return false;
    }
}

if (!function_exists('ctEnsureSessionStarted')) {
    function ctEnsureSessionStarted(): void {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }
        $lifetime = max(300, (int)(getenv('SESSION_LIFETIME') ?: 86400));
        $isHttps = ctIsHttpsRequest();
        if (!headers_sent()) {
            ini_set('session.gc_maxlifetime', (string)$lifetime);
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            session_set_cookie_params([
                'lifetime' => $lifetime,
                'path' => '/',
                'domain' => '',
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
    }
}

// Include standard format helper
require_once __DIR__ . '/../includes/format_helper.php';

return [
    'app' => [
        'name' => APP_NAME,
        'tagline' => 'Sponsorship Escrow & Content Verification Platform',
        'base_url' => BASE_URL,
        'env' => $ctEnv,
        'debug' => $ctDebug,
        'simulated_mode' => true,
    ],

    'database' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => (int)(getenv('DB_PORT') ?: 3306),
        'dbname' => getenv('DB_NAME') ?: 'creatortrust',
        'username' => getenv('DB_USER') ?: 'root',
        'password' => getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : null,
        'charset' => 'utf8mb4',
    ],

    'verification' => [
        // Strict SSRF Allowlist: Only verified public social networks
        'allowed_hosts' => [
            'youtube.com',
            'www.youtube.com',
            'm.youtube.com',
            'youtu.be',
            'instagram.com',
            'www.instagram.com',
            'm.instagram.com',
            'tiktok.com',
            'www.tiktok.com',
            'facebook.com',
            'www.facebook.com',
            'm.facebook.com',
            'fb.watch',
            'twitter.com',
            'www.twitter.com',
            'x.com',
            'www.x.com',
            'linkedin.com',
            'www.linkedin.com',
        ],
        'allowed_schemes' => ['https'],
        'default_retention_hours' => 24,
        'demo_accelerated_mode' => true, // Allows instant demo progression without waiting 24 real hours
        'curl_timeout' => 8,
        'curl_connect_timeout' => 5,
        'user_agent' => 'CreatorTrust-VerificationBot/1.0 (+https://creatortrust.io/bot; safe educational validator)',
    ],

    'security' => [
        'session_lifetime' => max(300, (int)(getenv('SESSION_LIFETIME') ?: 86400)),
        'csrf_token_name' => 'ct_csrf_token',
        'encryption_key' => trim((string)(getenv('BANK_ENCRYPTION_KEY') ?: getenv('APP_ENCRYPTION_KEY') ?: '')),
    ],

    'razorpay' => [
        // Read strictly from environment variables; never hardcode API keys or secrets.
        'key_id' => trim((string)(getenv('RAZORPAY_KEY_ID') ?: '')),
        'key_secret' => trim((string)(getenv('RAZORPAY_KEY_SECRET') ?: '')),
        'currency' => 'INR',
    ],

    'instagram_graph' => [
        // Official Meta / Instagram Graph API & oEmbed credentials (read strictly from env; optional)
        'access_token' => trim((string)(getenv('INSTAGRAM_GRAPH_ACCESS_TOKEN') ?: '')),
        'ig_user_id' => trim((string)(getenv('INSTAGRAM_IG_USER_ID') ?: '')),
        'oembed_token' => trim((string)(getenv('INSTAGRAM_OEMBED_TOKEN') ?: '')),
        'meta_app_id' => trim((string)(getenv('META_APP_ID') ?: '')),
        'meta_app_secret' => trim((string)(getenv('META_APP_SECRET') ?: '')),
    ],
];
