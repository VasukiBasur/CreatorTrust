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

// Detect Base URL dynamically for portable deployment (XAMPP subfolder, PHP built-in server, etc.)
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? "https://" : "http://";
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));

// Normalize root path (strip nested directories like /campaigns, /auth, etc.)
$baseParts = explode('/', trim($scriptDir, '/'));
$rootSegment = '';
if (!empty($baseParts[0]) && !in_array($baseParts[0], ['auth', 'campaigns', 'api', 'cli', 'includes', 'docs'])) {
    $rootSegment = '/' . $baseParts[0];
}

if (!defined('BASE_URL')) define('BASE_URL', $protocol . $host . $rootSegment);

// Include standard format helper
require_once __DIR__ . '/../includes/format_helper.php';

return [
    'app' => [
        'name' => APP_NAME,
        'tagline' => 'Sponsorship Escrow & Content Verification Platform',
        'base_url' => BASE_URL,
        'env' => 'development',
        'debug' => true,
        'simulated_mode' => true,
    ],

    'database' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => (int)(getenv('DB_PORT') ?: 3306),
        'dbname' => getenv('DB_NAME') ?: 'creatortrust',
        'username' => getenv('DB_USER') ?: 'root',
        'password' => (getenv('DB_PASS') !== false && getenv('DB_PASS') !== null) ? getenv('DB_PASS') : 'root@123', // MySQL root password (auto-falls back to '' if blank)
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
        'session_lifetime' => 86400,
        'csrf_token_name' => 'ct_csrf_token',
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
