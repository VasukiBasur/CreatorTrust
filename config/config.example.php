<?php
/**
 * CreatorTrust — Configuration Template
 * Copy this file to `config.php` and update with your local XAMPP MySQL credentials.
 */

return [
    'app' => [
        'name' => 'CreatorTrust',
        'tagline' => 'Sponsorship Escrow & Content Verification Platform',
        'base_url' => 'http://localhost/CollabVault', // Adjust to your XAMPP htdocs or virtual host
        'env' => 'development', // 'development' or 'production'
        'debug' => true,
        'simulated_mode' => true, // Flag emphasizing educational prototype (no real fiat money)
    ],

    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'dbname' => 'creatortrust',
        'username' => 'root',
        'password' => '', // Default XAMPP MySQL password is empty
        'charset' => 'utf8mb4',
    ],

    'verification' => [
        // Allowed public social hosts for SSRF prevention
        'allowed_hosts' => [
            'youtube.com',
            'www.youtube.com',
            'youtu.be',
            'instagram.com',
            'www.instagram.com',
            'tiktok.com',
            'www.tiktok.com',
            'twitter.com',
            'x.com',
            'linkedin.com',
            'www.linkedin.com',
        ],
        // Allowed protocols
        'allowed_schemes' => ['https'],
        // Default retention verification window (in hours)
        'default_retention_hours' => 24,
        // Rapid demo testing mode: accelerate hour checks (e.g., 60 seconds per simulated stage)
        'demo_accelerated_mode' => true,
        // cURL timeout in seconds
        'curl_timeout' => 8,
        'curl_connect_timeout' => 5,
        'user_agent' => 'CreatorTrust-VerificationBot/1.0 (+https://creatortrust.io/bot; safe educational validator)',
    ],

    'security' => [
        'session_lifetime' => 86400, // 24 hours
        'csrf_token_name' => 'ct_csrf_token',
    ],
];
