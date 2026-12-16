<?php
/**
 * CreatorTrust — Official Instagram Graph API & Meta oEmbed Adapter
 * Supports Instagram Professional accounts (Creator / Business) when official Meta App
 * or OAuth credentials are configured via environment variables.
 * Never attempts to bypass authentication, private visibility, or Meta rate/bot protections.
 */

require_once __DIR__ . '/../config/config.php';

class InstagramGraphService {

    public static function getIntegrationStatus(): array {
        $cfg = require __DIR__ . '/../config/config.php';
        $igCfg = $cfg['instagram_graph'] ?? [];

        $graphToken = trim((string)($igCfg['access_token'] ?? getenv('INSTAGRAM_GRAPH_ACCESS_TOKEN') ?: ''));
        $igUserId = trim((string)($igCfg['ig_user_id'] ?? getenv('INSTAGRAM_IG_USER_ID') ?: ''));
        $oembedToken = trim((string)($igCfg['oembed_token'] ?? getenv('INSTAGRAM_OEMBED_TOKEN') ?: ''));
        $appId = trim((string)($igCfg['meta_app_id'] ?? getenv('META_APP_ID') ?: ''));
        $appSecret = trim((string)($igCfg['meta_app_secret'] ?? getenv('META_APP_SECRET') ?: ''));
        if ($oembedToken === '' && $appId !== '' && $appSecret !== '') {
            $oembedToken = $appId . '|' . $appSecret;
        }

        $graphConfigured = ($graphToken !== '' && $igUserId !== '');
        $oembedConfigured = ($oembedToken !== '');

        return [
            'graph_api_configured' => $graphConfigured,
            'oembed_configured' => $oembedConfigured,
            'any_configured' => $graphConfigured || $oembedConfigured,
            'supported_account_types' => ['Instagram Business Account', 'Instagram Creator Account'],
            'unsupported_account_types' => ['Personal Private Accounts'],
            'required_permissions' => ['instagram_basic', 'pages_show_list', 'Meta oEmbed Read'],
            'status_label' => ($graphConfigured || $oembedConfigured)
                ? 'Official Meta Graph API Ready'
                : 'Unconfigured (Public Chromium + Manual Fallback Active)',
            'status_note' => ($graphConfigured || $oembedConfigured)
                ? 'Official Meta Graph API / oEmbed credentials detected for supported Creator & Business accounts.'
                : 'Set INSTAGRAM_GRAPH_ACCESS_TOKEN + INSTAGRAM_IG_USER_ID (or META_APP_ID + META_APP_SECRET for Meta oEmbed Read) in environment variables to enable official API verification for Creator & Business Instagram accounts.',
        ];
    }

    /**
     * Query official Instagram Graph API / Meta oEmbed for a canonical Reel/Post URL when configured.
     * Never scrapes private endpoints or fabricates metadata when credentials are absent.
     */
    public static function fetchOfficialReelEvidence(
        string $canonicalUrl,
        ?string $overrideToken = null,
        ?string $overrideIgUserId = null
    ): array {
        $cfg = require __DIR__ . '/../config/config.php';
        $igCfg = $cfg['instagram_graph'] ?? [];

        $token = trim((string)($overrideToken ?? ($igCfg['access_token'] ?? getenv('INSTAGRAM_GRAPH_ACCESS_TOKEN') ?: '')));
        $igUserId = trim((string)($overrideIgUserId ?? ($igCfg['ig_user_id'] ?? getenv('INSTAGRAM_IG_USER_ID') ?: '')));
        $oembedToken = trim((string)($igCfg['oembed_token'] ?? getenv('INSTAGRAM_OEMBED_TOKEN') ?: ''));
        $appId = trim((string)($igCfg['meta_app_id'] ?? getenv('META_APP_ID') ?: ''));
        $appSecret = trim((string)($igCfg['meta_app_secret'] ?? getenv('META_APP_SECRET') ?: ''));
        if ($oembedToken === '' && $appId !== '' && $appSecret !== '') {
            $oembedToken = $appId . '|' . $appSecret;
        }

        // 1. Official IG Professional Account media lookup (Creator/Business connected account)
        if ($token !== '' && $igUserId !== '') {
            $endpoint = 'https://graph.facebook.com/v21.0/' . rawurlencode($igUserId) . '/media'
                . '?fields=' . urlencode('id,media_type,media_product_type,media_url,thumbnail_url,permalink,timestamp,username,caption')
                . '&limit=50&access_token=' . urlencode($token);
            $resp = self::safeGraphGetJson($endpoint);
            if (!empty($resp['ok']) && !empty($resp['data']['data']) && is_array($resp['data']['data'])) {
                $normTarget = rtrim(strtolower($canonicalUrl), '/');
                foreach ($resp['data']['data'] as $item) {
                    $perm = rtrim(strtolower((string)($item['permalink'] ?? '')), '/');
                    if ($perm !== '' && $perm === $normTarget) {
                        return [
                            'available' => true,
                            'configured' => true,
                            'source' => 'INSTAGRAM_GRAPH_API',
                            'media_id' => (string)($item['id'] ?? ''),
                            'media_type' => (string)($item['media_product_type'] ?? ($item['media_type'] ?? 'REEL')),
                            'permalink' => (string)($item['permalink'] ?? $canonicalUrl),
                            'thumbnail_url' => (string)($item['thumbnail_url'] ?? ($item['media_url'] ?? '')),
                            'username' => (string)($item['username'] ?? ''),
                            'caption' => (string)($item['caption'] ?? ''),
                            'timestamp' => (string)($item['timestamp'] ?? ''),
                            'http_code' => (int)$resp['http_code'],
                        ];
                    }
                }
                return [
                    'available' => false,
                    'configured' => true,
                    'source' => 'INSTAGRAM_GRAPH_API',
                    'http_code' => (int)$resp['http_code'],
                    'reason' => 'Connected Professional Instagram account did not list a matching media permalink for this URL.',
                ];
            }
            return [
                'available' => false,
                'configured' => true,
                'source' => 'INSTAGRAM_GRAPH_API',
                'http_code' => (int)($resp['http_code'] ?? 0),
                'reason' => (string)($resp['error'] ?? 'Instagram Graph API request did not return valid media data.'),
            ];
        }

        // 2. Official Meta oEmbed Read lookup (when App token is configured)
        if ($oembedToken !== '') {
            $endpoint = 'https://graph.facebook.com/v21.0/instagram_oembed'
                . '?url=' . urlencode($canonicalUrl)
                . '&omitscript=true&access_token=' . urlencode($oembedToken);
            $resp = self::safeGraphGetJson($endpoint);
            if (!empty($resp['ok']) && !empty($resp['data']) && is_array($resp['data'])) {
                $d = $resp['data'];
                return [
                    'available' => !empty($d['thumbnail_url']) || !empty($d['author_name']),
                    'configured' => true,
                    'source' => 'META_OEMBED_API',
                    'permalink' => $canonicalUrl,
                    'thumbnail_url' => (string)($d['thumbnail_url'] ?? ''),
                    'username' => (string)($d['author_name'] ?? ''),
                    'caption' => (string)($d['title'] ?? ''),
                    'http_code' => (int)$resp['http_code'],
                ];
            }
            return [
                'available' => false,
                'configured' => true,
                'source' => 'META_OEMBED_API',
                'http_code' => (int)($resp['http_code'] ?? 0),
                'reason' => (string)($resp['error'] ?? 'Meta oEmbed Read did not return media metadata.'),
            ];
        }

        return [
            'available' => false,
            'configured' => false,
            'source' => 'NONE',
            'reason' => 'Official Instagram Graph API / Meta oEmbed not configured.',
        ];
    }

    private static function safeGraphGetJson(string $url): array {
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
        if (!in_array($host, ['graph.facebook.com', 'graph.instagram.com'], true)) {
            return ['ok' => false, 'http_code' => 403, 'error' => 'Blocked non-Meta Graph API host.'];
        }
        $ip = @gethostbyname($host);
        if ($ip && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return ['ok' => false, 'http_code' => 403, 'error' => 'Graph API host resolved to disallowed IP.'];
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'CreatorTrust-InstagramGraphAdapter/1.0',
        ];
        if (empty(ini_get('curl.cainfo')) && defined('CURLSSLOPT_NATIVE_CA')) {
            $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '' || !is_string($body)) {
            return ['ok' => false, 'http_code' => $httpCode, 'error' => $err ?: 'Empty Graph API response'];
        }
        $json = json_decode($body, true);
        if ($httpCode >= 200 && $httpCode < 300 && is_array($json) && empty($json['error'])) {
            return ['ok' => true, 'http_code' => $httpCode, 'data' => $json];
        }
        $apiErr = is_array($json['error'] ?? null) ? ($json['error']['message'] ?? 'Meta API error') : "HTTP {$httpCode}";
        return ['ok' => false, 'http_code' => $httpCode, 'error' => (string)$apiErr];
    }
}
