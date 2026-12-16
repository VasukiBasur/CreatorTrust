<?php
/**
 * CreatorTrust — Automatic Link Verification, Playwright Screenshot Capture & Retention Monitoring Service
 * Handles SSRF-protected HTTP verification, real Chrome/Playwright page capture,
 * normalized DB persistence (link_verifications, content_snapshots, verification_jobs),
 * and scheduled/manual retention checks without fabricating evidence.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/InstagramGraphService.php';

class ContentVerificationService {

    /**
     * Normalize social media URLs (especially Instagram Reels/Posts) by removing tracking parameters
     * and standardizing canonical hosts/paths before probing or Playwright capture.
     */
    public static function normalizeContentUrl(string $url): array {
        $trimmed = trim($url);
        if ($trimmed === '' || !filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return [
                'submitted_url' => $trimmed,
                'canonical_url' => $trimmed,
                'platform' => 'unknown',
                'was_normalized' => false,
            ];
        }
        $parsed = parse_url($trimmed);
        $scheme = strtolower((string)($parsed['scheme'] ?? 'https'));
        $host = strtolower((string)($parsed['host'] ?? ''));
        $path = (string)($parsed['path'] ?? '/');
        $query = (string)($parsed['query'] ?? '');
        $fragment = (string)($parsed['fragment'] ?? '');
        $wasNormalized = false;
        $platform = 'social';

        if (in_array($host, ['instagram.com', 'www.instagram.com', 'm.instagram.com'], true)) {
            $platform = 'instagram';
            $canonHost = 'www.instagram.com';
            if ($host !== $canonHost) {
                $wasNormalized = true;
            }
            $cleanPath = rtrim($path, '/');
            if (preg_match('#^/reels/([A-Za-z0-9_-]+)$#i', $cleanPath, $m)) {
                $canonPath = '/reel/' . $m[1] . '/';
                $wasNormalized = true;
            } elseif (preg_match('#^/(reel|p|tv)/([A-Za-z0-9_-]+)$#i', $cleanPath, $m)) {
                $canonPath = '/' . strtolower($m[1]) . '/' . $m[2] . '/';
                if ($path !== $canonPath) {
                    $wasNormalized = true;
                }
            } elseif (preg_match('#^/([A-Za-z0-9_.]+)/(reel|p|tv)/([A-Za-z0-9_-]+)$#i', $cleanPath, $m)) {
                $canonPath = '/' . strtolower($m[2]) . '/' . $m[3] . '/';
                $wasNormalized = true;
            } else {
                $canonPath = ($path === '' ? '/' : $path);
            }
            if ($query !== '' || $fragment !== '') {
                $wasNormalized = true;
            }
            $canonical = $scheme . '://' . $canonHost . $canonPath;
            return [
                'submitted_url' => $trimmed,
                'canonical_url' => $canonical,
                'platform' => 'instagram',
                'was_normalized' => $wasNormalized,
            ];
        } elseif (str_contains($host, 'youtube') || $host === 'youtu.be') {
            $platform = 'youtube';
        } elseif (str_contains($host, 'tiktok')) {
            $platform = 'tiktok';
        } elseif (str_contains($host, 'facebook') || $host === 'fb.watch') {
            $platform = 'facebook';
        } elseif ($host === 'x.com' || $host === 'www.x.com' || str_contains($host, 'twitter')) {
            $platform = 'x';
        } elseif (str_contains($host, 'linkedin')) {
            $platform = 'linkedin';
        }

        return [
            'submitted_url' => $trimmed,
            'canonical_url' => $trimmed,
            'platform' => $platform,
            'was_normalized' => false,
        ];
    }

    /**
     * Format the explicit 5-state capture classification clearly distinguishing
     * URL Accessible, Screenshot Captured, Login Required, CAPTCHA / Bot Protection, and Capture Unavailable.
     */
    public static function formatCaptureOutcomeBadge(
        ?string $captureStatus,
        ?string $captureOutcome = null,
        ?string $linkStatus = null,
        bool $hasValidImage = false
    ): array {
        $cap = strtoupper(trim((string)($captureStatus ?? 'PENDING')));
        $out = strtoupper(trim((string)($captureOutcome ?? '')));
        $lnk = strtoupper(trim((string)($linkStatus ?? 'PENDING')));
        $urlAccessible = ($lnk === 'VERIFIED');

        if ($cap === 'CAPTURED' && $hasValidImage) {
            return [
                'key' => 'CAPTURED',
                'label' => 'Screenshot Captured',
                'short_label' => 'Captured',
                'badge' => 'approved',
                'url_accessible' => true,
                'screenshot_captured' => true,
            ];
        }
        if ($out === 'LOGIN_REQUIRED') {
            return [
                'key' => 'LOGIN_REQUIRED',
                'label' => 'Login Required',
                'short_label' => 'Login Required',
                'badge' => 'warning',
                'url_accessible' => $urlAccessible,
                'screenshot_captured' => false,
            ];
        }
        if ($out === 'BOT_PROTECTION') {
            return [
                'key' => 'BOT_PROTECTION',
                'label' => 'CAPTCHA / Bot Protection',
                'short_label' => 'Bot Protection',
                'badge' => 'warning',
                'url_accessible' => $urlAccessible,
                'screenshot_captured' => false,
            ];
        }
        if ($cap === 'PENDING') {
            return [
                'key' => $urlAccessible ? 'URL_ACCESSIBLE' : 'PENDING',
                'label' => $urlAccessible ? 'URL Accessible' : 'Capture Pending',
                'short_label' => $urlAccessible ? 'URL Accessible' : 'Pending',
                'badge' => 'pending',
                'url_accessible' => $urlAccessible,
                'screenshot_captured' => false,
            ];
        }
        if ($cap === 'FAILED') {
            return [
                'key' => 'FAILED',
                'label' => 'Capture Failed',
                'short_label' => 'Failed',
                'badge' => 'rejected',
                'url_accessible' => $urlAccessible,
                'screenshot_captured' => false,
            ];
        }
        return [
            'key' => 'CAPTURE_UNAVAILABLE',
            'label' => 'Capture Unavailable',
            'short_label' => 'Unavailable',
            'badge' => 'warning',
            'url_accessible' => $urlAccessible,
            'screenshot_captured' => false,
        ];
    }

    private static function getVerificationConfig(): array {
        static $cfg = null;
        if ($cfg === null) {
            $loaded = require __DIR__ . '/../config/config.php';
            $cfg = is_array($loaded) ? $loaded : [];
        }
        return $cfg;
    }

    /**
     * Validate HTTPS URL format, platform allowlist, and guard against SSRF / private IP resolution.
     */
    public static function validateUrlAndDetectPlatform(string $url): array {
        $url = trim($url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return [
                'valid' => false,
                'link_status' => 'INVALID_LINK',
                'platform' => 'unknown',
                'host' => '',
                'ip' => null,
                'reason' => 'Invalid URL format.',
            ];
        }
        $parsed = parse_url($url);
        $scheme = strtolower((string)($parsed['scheme'] ?? ''));
        $host = strtolower((string)($parsed['host'] ?? ''));

        if ($scheme !== 'https' || $host === '') {
            return [
                'valid' => false,
                'link_status' => 'INVALID_LINK',
                'platform' => 'unknown',
                'host' => $host,
                'ip' => null,
                'reason' => 'Only secure HTTPS social media URLs are permitted.',
            ];
        }

        $config = self::getVerificationConfig();
        $allowedHosts = $config['verification']['allowed_hosts'] ?? [
            'youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be',
            'instagram.com', 'www.instagram.com', 'm.instagram.com',
            'tiktok.com', 'www.tiktok.com',
            'facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.watch',
            'twitter.com', 'www.twitter.com', 'x.com', 'www.x.com',
            'linkedin.com', 'www.linkedin.com',
        ];
        if (!in_array($host, $allowedHosts, true)) {
            return [
                'valid' => false,
                'link_status' => 'INVALID_LINK',
                'platform' => 'unknown',
                'host' => $host,
                'ip' => null,
                'reason' => "Host '{$host}' is not on the approved social platform allowlist.",
            ];
        }

        $platform = 'social';
        if (str_contains($host, 'youtube') || $host === 'youtu.be') {
            $platform = 'youtube';
        } elseif (str_contains($host, 'instagram')) {
            $platform = 'instagram';
        } elseif (str_contains($host, 'tiktok')) {
            $platform = 'tiktok';
        } elseif (str_contains($host, 'facebook') || $host === 'fb.watch') {
            $platform = 'facebook';
        } elseif ($host === 'x.com' || $host === 'www.x.com' || str_contains($host, 'twitter')) {
            $platform = 'x';
        } elseif (str_contains($host, 'linkedin')) {
            $platform = 'linkedin';
        }

        $ip = @gethostbyname($host);
        $resolvedIp = ($ip && $ip !== $host) ? $ip : null;
        if ($resolvedIp && filter_var($resolvedIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return [
                'valid' => false,
                'link_status' => 'FAILED',
                'platform' => $platform,
                'host' => $host,
                'ip' => $resolvedIp,
                'reason' => "SSRF Protection blocked private or reserved IP ({$resolvedIp}).",
            ];
        }

        return [
            'valid' => true,
            'link_status' => 'PENDING',
            'platform' => $platform,
            'host' => $host,
            'ip' => $resolvedIp,
            'reason' => 'URL format and SSRF checks passed.',
        ];
    }

    /**
     * Check public accessibility via SSRF-safe cURL with safe redirect validation.
     * Distinguishes Verified, Failed (confirmed 404/410), and Inaccessible (login wall/429/timeout).
     */
    public static function probeUrlAccessibility(string $url): array {
        $norm = self::normalizeContentUrl($url);
        $probeTarget = $norm['canonical_url'] !== '' ? $norm['canonical_url'] : $url;
        $val = self::validateUrlAndDetectPlatform($probeTarget);
        if (empty($val['valid'])) {
            return [
                'link_status' => $val['link_status'],
                'retention_status' => $val['link_status'] === 'INVALID_LINK' ? 'UNAVAILABLE' : 'REMOVED',
                'probe_status' => 'FAILED',
                'platform' => $val['platform'],
                'http_code' => $val['link_status'] === 'INVALID_LINK' ? 400 : 403,
                'resolved_ip' => $val['ip'],
                'final_url' => $probeTarget,
                'canonical_url' => $probeTarget,
                'latency_ms' => 0,
                'raw_headers' => '',
                'summary' => $val['reason'],
                'error_details' => $val['reason'],
            ];
        }

        $config = self::getVerificationConfig();
        $t0 = microtime(true);
        $ch = curl_init($probeTarget);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => (int)($config['verification']['curl_timeout'] ?? 8),
            CURLOPT_CONNECTTIMEOUT => (int)($config['verification']['curl_connect_timeout'] ?? 5),
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (empty(ini_get('curl.cainfo')) && defined('CURLSSLOPT_NATIVE_CA')) {
            $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($ch, $opts);
        $rawResp = curl_exec($ch);
        $latencyMs = max(1, (int)((microtime(true) - $t0) * 1000));
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hdrSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $finalUrl = (string)(curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $url);
        $curlErr = curl_error($ch);
        curl_close($ch);

        // Validate redirected host stays SSRF-safe
        $finalHost = strtolower((string)(parse_url($finalUrl, PHP_URL_HOST) ?? ''));
        if ($finalHost !== '' && $finalHost !== $val['host']) {
            $redirIp = @gethostbyname($finalHost);
            if ($redirIp && filter_var($redirIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return [
                    'link_status' => 'FAILED',
                    'retention_status' => 'UNAVAILABLE',
                    'probe_status' => 'FAILED',
                    'platform' => $val['platform'],
                    'http_code' => 403,
                    'resolved_ip' => $redirIp,
                    'final_url' => $finalUrl,
                    'latency_ms' => $latencyMs,
                    'raw_headers' => '',
                    'summary' => "Redirect target resolved to private/reserved IP ({$redirIp}). Blocked by SSRF guard.",
                    'error_details' => 'Unsafe redirect blocked.',
                ];
            }
        }

        $rawHeaders = is_string($rawResp) ? substr(trim(substr($rawResp, 0, $hdrSize)), 0, 1200) : '';
        $bodySnippet = is_string($rawResp) ? strtolower(substr($rawResp, $hdrSize, 8000)) : '';

        if ($curlErr !== '') {
            return [
                'link_status' => 'INACCESSIBLE',
                'retention_status' => 'UNAVAILABLE',
                'probe_status' => 'INCONCLUSIVE',
                'platform' => $val['platform'],
                'http_code' => $httpCode ?: 0,
                'resolved_ip' => $val['ip'],
                'final_url' => $finalUrl,
                'latency_ms' => $latencyMs,
                'raw_headers' => $rawHeaders,
                'summary' => "Temporary network or SSL timeout ({$curlErr}). Not marked invalid or removed.",
                'error_details' => $curlErr,
            ];
        }

        $lowFinal = strtolower($finalUrl);
        $isLoginWall = str_contains($lowFinal, '/accounts/login')
            || str_contains($lowFinal, 'accounts.google.com')
            || str_contains($lowFinal, '/checkpoint/');

        $isRemovedBody = str_contains($bodySnippet, "video isn't available anymore")
            || str_contains($bodySnippet, 'this video is unavailable')
            || str_contains($bodySnippet, '"status":"error"')
            || str_contains($bodySnippet, "sorry, this page isn't available");

        if ($httpCode === 404 || $httpCode === 410 || ($httpCode >= 200 && $httpCode < 400 && $isRemovedBody)) {
            return [
                'link_status' => 'FAILED',
                'retention_status' => 'REMOVED',
                'probe_status' => 'FAILED',
                'platform' => $val['platform'],
                'http_code' => $httpCode ?: 404,
                'resolved_ip' => $val['ip'],
                'final_url' => $finalUrl,
                'latency_ms' => $latencyMs,
                'raw_headers' => $rawHeaders,
                'summary' => "HTTP {$httpCode} — Public content appears deleted or unavailable on {$val['platform']}.",
                'error_details' => 'Content missing or removed.',
            ];
        }

        if ($isLoginWall || in_array($httpCode, [401, 403, 429], true) || $httpCode >= 500 || $httpCode === 0) {
            $why = $isLoginWall
                ? 'Platform redirected automated probe to a login wall.'
                : ($httpCode === 429
                    ? 'Platform rate-limited automated probe (HTTP 429).'
                    : "Automated probe blocked or temporary error (HTTP {$httpCode}).");
            return [
                'link_status' => 'INACCESSIBLE',
                'retention_status' => 'UNAVAILABLE',
                'probe_status' => 'INCONCLUSIVE',
                'platform' => $val['platform'],
                'http_code' => $httpCode,
                'resolved_ip' => $val['ip'],
                'final_url' => $finalUrl,
                'latency_ms' => $latencyMs,
                'raw_headers' => $rawHeaders,
                'summary' => "{$why} Link remains valid format; capture/check marked Unavailable.",
                'error_details' => $why,
            ];
        }

        return [
            'link_status' => 'VERIFIED',
            'retention_status' => 'RETAINED',
            'probe_status' => 'VERIFIED',
            'platform' => $val['platform'],
            'http_code' => $httpCode,
            'resolved_ip' => $val['ip'],
            'final_url' => $finalUrl,
            'latency_ms' => $latencyMs,
            'raw_headers' => $rawHeaders,
            'summary' => "HTTP {$httpCode} OK — Public {$val['platform']} link verified accessible.",
            'error_details' => null,
        ];
    }

    public static function checkpointLabelForNumber(int $checkNumber): string {
        return match ($checkNumber) {
            0 => 'Initial Submission Evidence',
            1 => 'Initial Snapshot',
            2 => '12-Hour Snapshot',
            3 => '24-Hour Snapshot',
            99 => 'Manual Fallback Evidence',
            default => 'Retention Check #' . $checkNumber,
        };
    }

    /**
     * Pure-PHP 256-bit perceptual luminance hash (64 hex chars) for PNG screenshots without requiring ext-gd.
     */
    public static function computePngVisualHash(?string $filePath): ?string {
        if (!$filePath || !is_file($filePath) || @filesize($filePath) < 64) {
            return null;
        }
        $raw = @file_get_contents($filePath);
        if ($raw === false || substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return hash_file('sha256', $filePath) ?: null;
        }

        $offset = 8;
        $len = strlen($raw);
        $width = 0;
        $height = 0;
        $bitDepth = 8;
        $colorType = 2;
        $idat = '';

        while ($offset + 8 <= $len) {
            $chunkLenArr = unpack('N', substr($raw, $offset, 4));
            $chunkLen = $chunkLenArr ? (int)$chunkLenArr[1] : 0;
            $chunkType = substr($raw, $offset + 4, 4);
            $dataStart = $offset + 8;
            if ($chunkLen < 0 || $dataStart + $chunkLen + 4 > $len) {
                break;
            }
            $chunkData = substr($raw, $dataStart, $chunkLen);
            if ($chunkType === 'IHDR' && $chunkLen >= 13) {
                $ihdr = unpack('Nw/Nh/Cbd/Cct', substr($chunkData, 0, 10));
                if ($ihdr) {
                    $width = (int)$ihdr['w'];
                    $height = (int)$ihdr['h'];
                    $bitDepth = (int)$ihdr['bd'];
                    $colorType = (int)$ihdr['ct'];
                }
            } elseif ($chunkType === 'IDAT') {
                $idat .= $chunkData;
            } elseif ($chunkType === 'IEND') {
                break;
            }
            $offset = $dataStart + $chunkLen + 4;
        }

        $bppMap = [0 => 1, 2 => 3, 4 => 2, 6 => 4];
        if ($width <= 0 || $height <= 0 || $bitDepth !== 8 || !isset($bppMap[$colorType]) || $idat === '') {
            return substr(hash('sha256', $width . 'x' . $height . '|' . hash_file('sha256', $filePath)), 0, 64);
        }

        $bpp = $bppMap[$colorType];
        $stride = 1 + ($width * $bpp);
        if ($stride * $height > 65000000) {
            return substr(hash('sha256', $width . 'x' . $height . '|' . hash_file('sha256', $filePath)), 0, 64);
        }

        $inflated = @gzuncompress($idat);
        if ($inflated === false || strlen($inflated) < ($stride * $height)) {
            return substr(hash('sha256', $width . 'x' . $height . '|' . hash_file('sha256', $filePath)), 0, 64);
        }

        $gridSize = 16;
        $sampleHeight = min($height, 900);
        $sampleRows = [];
        for ($gy = 0; $gy < $gridSize; $gy++) {
            $sampleRows[] = min($sampleHeight - 1, (int)floor((($gy + 0.5) * $sampleHeight) / $gridSize));
        }
        $neededMaxRow = max($sampleRows);
        $prevRow = str_repeat("\x00", $width * $bpp);
        $samples = [];
        $sampleSet = array_flip($sampleRows);

        for ($y = 0; $y <= $neededMaxRow; $y++) {
            $rowStart = $y * $stride;
            $filter = ord($inflated[$rowStart]);
            $scan = substr($inflated, $rowStart + 1, $width * $bpp);
            $recon = '';
            $rowBytes = $width * $bpp;

            if ($filter === 0) {
                $recon = $scan;
            } else {
                $bytes = [];
                for ($i = 0; $i < $rowBytes; $i++) {
                    $xVal = ord($scan[$i]);
                    $a = ($i >= $bpp) ? $bytes[$i - $bpp] : 0;
                    $b = ord($prevRow[$i]);
                    $c = ($i >= $bpp) ? ord($prevRow[$i - $bpp]) : 0;
                    if ($filter === 1) {
                        $val = ($xVal + $a) & 0xFF;
                    } elseif ($filter === 2) {
                        $val = ($xVal + $b) & 0xFF;
                    } elseif ($filter === 3) {
                        $val = ($xVal + (($a + $b) >> 1)) & 0xFF;
                    } else {
                        $p = $a + $b - $c;
                        $pa = abs($p - $a);
                        $pb = abs($p - $b);
                        $pc = abs($p - $c);
                        $pr = ($pa <= $pb && $pa <= $pc) ? $a : (($pb <= $pc) ? $b : $c);
                        $val = ($xVal + $pr) & 0xFF;
                    }
                    $bytes[$i] = $val;
                }
                $recon = pack('C*', ...$bytes);
            }

            if (isset($sampleSet[$y])) {
                $rowLum = [];
                for ($gx = 0; $gx <= $gridSize; $gx++) {
                    $px = min($width - 1, (int)floor(($gx * ($width - 1)) / $gridSize));
                    $pOff = $px * $bpp;
                    if ($bpp >= 3) {
                        $r = ord($recon[$pOff]);
                        $g = ord($recon[$pOff + 1]);
                        $bl = ord($recon[$pOff + 2]);
                        $rowLum[] = (0.299 * $r) + (0.587 * $g) + (0.114 * $bl);
                    } else {
                        $rowLum[] = (float)ord($recon[$pOff]);
                    }
                }
                $samples[$y] = $rowLum;
            }
            $prevRow = $recon;
        }

        // 16x16 horizontal difference hash (dHash) over top fold -> invariant to below-the-fold lazy scrollHeight drift
        $bits = [];
        foreach ($sampleRows as $sy) {
            $rowVals = $samples[$sy] ?? array_fill(0, $gridSize + 1, 0.0);
            for ($gx = 0; $gx < $gridSize; $gx++) {
                $bits[] = ($rowVals[$gx] >= $rowVals[$gx + 1]) ? 1 : 0;
            }
        }
        $hex = '';
        for ($i = 0; $i < 256; $i += 4) {
            $nibble = 0;
            for ($b = 0; $b < 4; $b++) {
                $nibble = ($nibble << 1) | ($bits[$i + $b] ?? 0);
            }
            $hex .= dechex($nibble);
        }
        return $hex;
    }

    /**
     * Compare a checkpoint PNG against the earliest captured baseline snapshot using perceptual Hamming + dimensions.
     */
    public static function compareVisualSnapshots(?string $baseHash, ?string $currHash, ?string $baseFile, ?string $currFile): array {
        if (!$baseFile || !$currFile || !is_file($baseFile) || !is_file($currFile)) {
            return [
                'similarity_pct' => null,
                'comparison_status' => 'UNAVAILABLE',
                'comparison_notes' => 'Baseline or current screenshot image unavailable for visual comparison.',
            ];
        }
        $shaBase = @hash_file('sha256', $baseFile);
        $shaCurr = @hash_file('sha256', $currFile);
        if ($shaBase && $shaCurr && hash_equals($shaBase, $shaCurr)) {
            return [
                'similarity_pct' => 100.00,
                'comparison_status' => 'MATCHED',
                'comparison_notes' => 'Exact pixel match with baseline snapshot (100% identical).',
            ];
        }

        $bH = $baseHash ?: self::computePngVisualHash($baseFile);
        $cH = $currHash ?: self::computePngVisualHash($currFile);
        $bInfo = @getimagesize($baseFile);
        $cInfo = @getimagesize($currFile);
        $widthRatio = 1.0;
        if ($bInfo && $cInfo && !empty($bInfo[0]) && !empty($cInfo[0])) {
            $minW = min((int)$bInfo[0], (int)$cInfo[0]);
            $maxW = max((int)$bInfo[0], (int)$cInfo[0]);
            if ($maxW > 0) {
                $widthRatio = $minW / $maxW;
            }
        }

        if ($bH && $cH && strlen($bH) === strlen($cH) && ctype_xdigit($bH) && ctype_xdigit($cH)) {
            $len = strlen($bH);
            $totalBits = $len * 4;
            $diffBits = 0;
            $pop4 = [0,1,1,2,1,2,2,3,1,2,2,3,2,3,3,4];
            for ($i = 0; $i < $len; $i++) {
                $xor = hexdec($bH[$i]) ^ hexdec($cH[$i]);
                $diffBits += $pop4[$xor & 0xF];
            }
            $hashSim = max(0.0, (1.0 - ($diffBits / max(1, $totalBits))) * 100.0);
            $simPct = round(($hashSim * 0.90) + (($widthRatio * 100.0) * 0.10), 2);
        } else {
            $simPct = round($widthRatio * 100.0, 2);
        }

        if ($simPct >= 82.0) {
            return [
                'similarity_pct' => $simPct,
                'comparison_status' => 'MATCHED',
                'comparison_notes' => "Baseline vs current screenshot matched ({$simPct}% structural similarity).",
            ];
        }
        if ($simPct >= 62.0) {
            return [
                'similarity_pct' => $simPct,
                'comparison_status' => 'MINOR_CHANGE',
                'comparison_notes' => "Minor dynamic layout or player-frame variance detected ({$simPct}% similarity).",
            ];
        }
        return [
            'similarity_pct' => $simPct,
            'comparison_status' => 'VISUALLY_MODIFIED',
            'comparison_notes' => "Significant visual divergence detected ({$simPct}% similarity vs baseline) — flagged for review.",
        ];
    }

    /**
     * Validate that a stored evidence filename resolves safely inside uploads/evidence and is a real image > 100 bytes.
     */
    public static function resolveValidSnapshotFile(?string $fileName): ?string {
        $base = basename(trim((string)$fileName));
        if ($base === '' || !preg_match('/^[a-zA-Z0-9_.-]+$/', $base)) {
            return null;
        }
        $evidenceRoot = realpath(__DIR__ . '/../uploads/evidence');
        if (!$evidenceRoot) {
            return null;
        }
        $target = realpath($evidenceRoot . DIRECTORY_SEPARATOR . $base);
        if (!$target || strpos($target, $evidenceRoot . DIRECTORY_SEPARATOR) !== 0 || !is_file($target) || @filesize($target) <= 40) {
            return null;
        }
        $info = @getimagesize($target);
        $mime = $info['mime'] ?? '';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return null;
        }
        return $target;
    }

    /**
     * Invoke headless Playwright + Chrome/Chromium to capture an actual live screenshot PNG.
     * Prevents duplicate captures per (deliverable_id, event_key) or completed stage and never fabricates images.
     */
    public static function capturePageScreenshot(
        int $campaignId,
        int $deliverableId,
        int $creatorId,
        string $url,
        int $checkNumber,
        string $checkpointLabel,
        string $eventKey,
        ?int $verificationLogId = null,
        int $probeHttpCode = 0
    ): array {
        if (!Database::isConnected() || $deliverableId <= 0) {
            return ['capture_status' => 'CAPTURE_UNAVAILABLE', 'reason' => 'Database connection required.'];
        }

        // Canonical stage label for 1..3 checkpoints
        if (in_array($checkNumber, [1, 2, 3], true)) {
            $checkpointLabel = self::checkpointLabelForNumber($checkNumber);
        }

        // Prevent duplicate captures for same (deliverable_id, event_key) when already validly stored
        $existing = Database::fetch(
            "SELECT * FROM content_snapshots WHERE deliverable_id = ? AND event_key = ? LIMIT 1",
            [$deliverableId, $eventKey]
        );
        if ($existing) {
            $validExisting = ($existing['capture_status'] === 'CAPTURED') ? self::resolveValidSnapshotFile($existing['file_name'] ?? null) : null;
            if ($existing['capture_status'] !== 'CAPTURED' || $validExisting !== null) {
                return [
                    'id' => (int)$existing['id'],
                    'capture_status' => $existing['capture_status'] === 'CAPTURED' ? 'CAPTURED' : (string)$existing['capture_status'],
                    'filename' => $validExisting ? $existing['file_name'] : null,
                    'reason' => (string)($existing['failure_reason'] ?? ''),
                    'duplicate' => true,
                ];
            }
        }

        // Also prevent overwriting/duplicating an already CAPTURED screenshot for the same URL on scheduled stage 1..3
        if (in_array($checkNumber, [1, 2, 3], true)) {
            $stageCaptured = Database::fetch(
                "SELECT * FROM content_snapshots WHERE deliverable_id = ? AND check_number = ? AND capture_status = 'CAPTURED' ORDER BY id DESC LIMIT 1",
                [$deliverableId, $checkNumber]
            );
            if ($stageCaptured && self::resolveValidSnapshotFile($stageCaptured['file_name'] ?? null) !== null) {
                $sameUrl = trim((string)($stageCaptured['final_url'] ?? '')) === trim($url)
                    || ($verificationLogId && (int)($stageCaptured['verification_log_id'] ?? 0) === $verificationLogId);
                if ($sameUrl) {
                    return [
                        'id' => (int)$stageCaptured['id'],
                        'capture_status' => 'CAPTURED',
                        'filename' => $stageCaptured['file_name'],
                        'reason' => 'Live page screenshot already captured for this checkpoint.',
                        'duplicate' => true,
                    ];
                }
            }
        }

        $normUrlInfo = self::normalizeContentUrl($url);
        $captureTargetUrl = $normUrlInfo['canonical_url'] !== '' ? $normUrlInfo['canonical_url'] : $url;
        $isInstagram = ($normUrlInfo['platform'] === 'instagram');

        $evidenceDir = __DIR__ . '/../uploads/evidence';
        if (!is_dir($evidenceDir)) {
            @mkdir($evidenceDir, 0750, true);
        }

        $filename = "auto_{$campaignId}_d{$deliverableId}_chk{$checkNumber}_" . bin2hex(random_bytes(5)) . '.png';
        $absOut = realpath($evidenceDir) ? (realpath($evidenceDir) . DIRECTORY_SEPARATOR . $filename) : ($evidenceDir . '/' . $filename);
        $scriptPath = realpath(__DIR__ . '/../automation/capture_screenshot.js');

        $capStatus = 'CAPTURE_UNAVAILABLE';
        $captureOutcome = 'CAPTURE_UNAVAILABLE';
        $reason = 'Playwright capture service unavailable.';
        $filePath = null;
        $fileNameSaved = null;
        $fileSize = null;
        $mimeType = null;
        $pageTitle = null;
        $finalUrl = $captureTargetUrl;
        $httpCode = $probeHttpCode ?: null;
        $removedFlag = false;
        $diagArr = [
            'submitted_url' => $url,
            'normalized_url' => $captureTargetUrl,
            'was_normalized' => !empty($normUrlInfo['was_normalized']),
            'platform' => $normUrlInfo['platform'],
            'attempts' => 0,
            'duration_ms' => 0,
            'dismissed_overlay' => false,
            'reel_content_loaded' => false,
            'logs' => [],
        ];

        if (!$scriptPath || !is_file($scriptPath)) {
            $reason = 'Screenshot automation script missing on server.';
        } elseif (!function_exists('proc_open')) {
            $reason = 'PHP process execution unavailable for headless browser launch.';
        } else {
            $cliTimeoutMs = $isInstagram ? '26000' : '16000';
            $cmd = 'node ' . escapeshellarg($scriptPath)
                . ' ' . escapeshellarg('--url=' . $captureTargetUrl)
                . ' ' . escapeshellarg('--out=' . $absOut)
                . ' ' . escapeshellarg('--timeout=' . $cliTimeoutMs);

            $spec = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = @proc_open($cmd, $spec, $pipes, dirname(__DIR__));
            if (is_resource($proc)) {
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);

                $parsedJson = null;
                $lines = array_reverse(array_filter(array_map('trim', explode("\n", (string)$stdout))));
                foreach ($lines as $ln) {
                    $dec = json_decode($ln, true);
                    if (is_array($dec) && isset($dec['status'])) {
                        $parsedJson = $dec;
                        break;
                    }
                }

                if ($parsedJson) {
                    $finalUrl = (string)($parsedJson['finalUrl'] ?? $captureTargetUrl);
                    $pageTitle = !empty($parsedJson['pageTitle']) ? substr((string)$parsedJson['pageTitle'], 0, 250) : null;
                    if (!empty($parsedJson['httpCode'])) {
                        $httpCode = (int)$parsedJson['httpCode'];
                    }
                    $removedFlag = !empty($parsedJson['removed']);
                    $diagArr['attempts'] = (int)($parsedJson['attempts'] ?? 1);
                    $diagArr['duration_ms'] = (int)($parsedJson['durationMs'] ?? 0);
                    $diagArr['dismissed_overlay'] = !empty($parsedJson['dismissedOverlay']);
                    $diagArr['reel_content_loaded'] = !empty($parsedJson['reelContentLoaded']);
                    if (!empty($parsedJson['logs']) && is_array($parsedJson['logs'])) {
                        $diagArr['logs'] = array_slice(array_map('strval', $parsedJson['logs']), 0, 10);
                    }

                    if ($parsedJson['status'] === 'CAPTURED' && is_file($absOut) && filesize($absOut) > 100) {
                        $info = @getimagesize($absOut);
                        $detectedMime = $info['mime'] ?? 'image/png';
                        if (in_array($detectedMime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                            $capStatus = 'CAPTURED';
                            $captureOutcome = 'CAPTURED';
                            $filePath = 'uploads/evidence/' . $filename;
                            $fileNameSaved = $filename;
                            $fileSize = (int)filesize($absOut);
                            $mimeType = $detectedMime;
                            $reason = $isInstagram
                                ? 'Public Instagram Reel screenshot captured via Playwright Chrome.'
                                : 'Live page screenshot captured via Playwright Chrome.';
                        } else {
                            @unlink($absOut);
                            $capStatus = 'FAILED';
                            $captureOutcome = 'CAPTURE_UNAVAILABLE';
                            $reason = 'Captured file failed image verification.';
                        }
                    } else {
                        if (is_file($absOut)) {
                            @unlink($absOut);
                        }
                        $capStatus = $parsedJson['status'] === 'FAILED' ? 'FAILED' : 'CAPTURE_UNAVAILABLE';
                        $rawOutcome = strtoupper(trim((string)($parsedJson['captureOutcome'] ?? 'CAPTURE_UNAVAILABLE')));
                        $captureOutcome = in_array($rawOutcome, ['LOGIN_REQUIRED', 'BOT_PROTECTION', 'CAPTURE_UNAVAILABLE'], true)
                            ? $rawOutcome
                            : 'CAPTURE_UNAVAILABLE';
                        $reason = substr((string)($parsedJson['reason'] ?? 'Platform restricted automated browser capture.'), 0, 250);
                    }
                } else {
                    if (is_file($absOut)) {
                        @unlink($absOut);
                    }
                    $capStatus = 'CAPTURE_UNAVAILABLE';
                    $captureOutcome = 'CAPTURE_UNAVAILABLE';
                    $errHint = trim(substr((string)$stderr, 0, 160));
                    $reason = $errHint !== '' ? ("Capture process returned non-JSON: {$errHint}") : 'Playwright process returned no structured output.';
                }
            } else {
                $reason = 'Unable to launch Node Playwright capture subprocess.';
            }
        }

        // Check official Instagram Graph API status (does NOT bypass login/CAPTCHA; only logs official API state or enriches verified IG professional accounts)
        if ($isInstagram && class_exists('InstagramGraphService')) {
            $igGraphMeta = InstagramGraphService::getIntegrationStatus();
            $diagArr['instagram_graph_configured'] = !empty($igGraphMeta['any_configured']);
            if ($capStatus !== 'CAPTURED' && !empty($igGraphMeta['any_configured']) && !$removedFlag) {
                $igRes = InstagramGraphService::fetchOfficialReelEvidence($captureTargetUrl);
                $diagArr['instagram_graph_lookup'] = $igRes['reason'] ?? ($igRes['source'] ?? 'checked');
            }
        }
        if ($capStatus !== 'CAPTURED') {
            error_log("[CreatorTrust Capture] Deliverable #{$deliverableId} chk={$checkNumber} outcome={$captureOutcome} http={$httpCode} url={$captureTargetUrl} reason={$reason}");
        }
        $diagJson = json_encode($diagArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $snapVisualHash = null;
        $baselineSnapId = null;
        $simPct = null;
        $cmpStatus = 'UNAVAILABLE';
        $cmpNotes = substr($reason, 0, 240);

        if ($capStatus === 'CAPTURED' && $fileNameSaved && is_file($absOut)) {
            $snapVisualHash = self::computePngVisualHash($absOut);
            if (class_exists('DemoDataService')) {
                DemoDataService::ensureWorkflowSchemaEnhancements();
            }
            $baseSnap = Database::fetch(
                "SELECT id, visual_hash, file_name FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED' ORDER BY check_number ASC, id ASC LIMIT 1",
                [$deliverableId]
            );
            if (!$baseSnap) {
                $baselineSnapId = null;
                $simPct = 100.00;
                $cmpStatus = 'BASELINE';
                $cmpNotes = 'Initial full-page baseline screenshot captured.';
            } else {
                $baseFile = self::resolveValidSnapshotFile($baseSnap['file_name'] ?? null);
                $cmp = self::compareVisualSnapshots($baseSnap['visual_hash'] ?? null, $snapVisualHash, $baseFile, $absOut);
                $baselineSnapId = (int)$baseSnap['id'];
                $simPct = $cmp['similarity_pct'];
                $cmpStatus = $cmp['comparison_status'];
                $cmpNotes = $cmp['comparison_notes'];
            }
        }

        try {
            Database::execute(
                "INSERT INTO content_snapshots
                 (campaign_id, deliverable_id, creator_id, verification_log_id, checkpoint_label, check_number, capture_source, capture_status, capture_outcome, failure_reason, capture_diagnostics, file_path, file_name, file_size, mime_type, event_key, page_title, final_url, http_status_code, visual_hash, baseline_snapshot_id, similarity_pct, comparison_status, comparison_notes)
                 VALUES (?, ?, ?, ?, ?, ?, 'PLAYWRIGHT_AUTO', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $campaignId,
                    $deliverableId,
                    $creatorId,
                    $verificationLogId,
                    $checkpointLabel,
                    $checkNumber,
                    $capStatus,
                    $captureOutcome,
                    $reason,
                    $diagJson,
                    $filePath,
                    $fileNameSaved,
                    $fileSize,
                    $mimeType,
                    $eventKey,
                    $pageTitle,
                    substr($finalUrl, 0, 500),
                    $httpCode,
                    $snapVisualHash,
                    $baselineSnapId,
                    $simPct,
                    $cmpStatus,
                    $cmpNotes,
                ]
            );
            $snapId = (int)Database::lastInsertId();
        } catch (PDOException $pex) {
            if ((string)$pex->getCode() === '23000') {
                if ($fileNameSaved && is_file($absOut)) {
                    @unlink($absOut);
                }
                $raceRow = Database::fetch(
                    "SELECT * FROM content_snapshots WHERE deliverable_id = ? AND event_key = ? LIMIT 1",
                    [$deliverableId, $eventKey]
                );
                if ($raceRow) {
                    $raceValid = ($raceRow['capture_status'] === 'CAPTURED') ? self::resolveValidSnapshotFile($raceRow['file_name'] ?? null) : null;
                    return [
                        'id' => (int)$raceRow['id'],
                        'capture_status' => $raceValid ? 'CAPTURED' : (string)$raceRow['capture_status'],
                        'removed' => false,
                        'filename' => $raceValid ? $raceRow['file_name'] : null,
                        'reason' => (string)($raceRow['failure_reason'] ?? ''),
                        'http_code' => !empty($raceRow['http_status_code']) ? (int)$raceRow['http_status_code'] : $httpCode,
                        'page_title' => $raceRow['page_title'] ?? $pageTitle,
                        'final_url' => $raceRow['final_url'] ?? $finalUrl,
                        'visual_hash' => $raceRow['visual_hash'] ?? null,
                        'baseline_snapshot_id' => !empty($raceRow['baseline_snapshot_id']) ? (int)$raceRow['baseline_snapshot_id'] : null,
                        'similarity_pct' => isset($raceRow['similarity_pct']) && $raceRow['similarity_pct'] !== null ? (float)$raceRow['similarity_pct'] : null,
                        'comparison_status' => $raceRow['comparison_status'] ?? null,
                        'comparison_notes' => $raceRow['comparison_notes'] ?? null,
                        'duplicate' => true,
                    ];
                }
            }
            throw $pex;
        }

        if ($capStatus === 'CAPTURED' && $fileNameSaved && $verificationLogId) {
            $vlRow = Database::fetch("SELECT raw_headers FROM verification_logs WHERE id = ? LIMIT 1", [$verificationLogId]);
            $prevHdr = trim((string)($vlRow['raw_headers'] ?? ''));
            if (!str_contains($prevHdr, $fileNameSaved)) {
                $newHdr = ($prevHdr !== '' ? $prevHdr . "\n" : '') . "Evidence-File: {$fileNameSaved}";
                Database::execute("UPDATE verification_logs SET raw_headers = ? WHERE id = ?", [$newHdr, $verificationLogId]);
            }
        }

        // Update deliverable summary strictly without fabricating CAPTURED if another failed or no real file exists
        if ($capStatus === 'CAPTURED' && $fileNameSaved) {
            Database::execute(
                "UPDATE deliverables SET capture_status = 'CAPTURED', capture_outcome = 'CAPTURED', capture_reason = ?, capture_diagnostics = ? WHERE id = ?",
                [substr($reason, 0, 255), $diagJson, $deliverableId]
            );
        } else {
            $hasAnyValid = false;
            $priorCap = Database::query(
                "SELECT file_name FROM content_snapshots WHERE deliverable_id = ? AND capture_status = 'CAPTURED' ORDER BY id DESC LIMIT 5",
                [$deliverableId]
            );
            foreach ($priorCap as $pc) {
                if (self::resolveValidSnapshotFile($pc['file_name'] ?? null) !== null) {
                    $hasAnyValid = true;
                    break;
                }
            }
            Database::execute(
                "UPDATE deliverables SET capture_status = ?, capture_outcome = ?, capture_reason = ?, capture_diagnostics = ? WHERE id = ?",
                [$hasAnyValid ? 'CAPTURED' : $capStatus, $hasAnyValid ? 'CAPTURED' : $captureOutcome, substr($reason, 0, 255), $diagJson, $deliverableId]
            );
        }

        return [
            'id' => $snapId,
            'capture_status' => $capStatus,
            'capture_outcome' => $captureOutcome,
            'capture_diagnostics' => $diagArr,
            'removed' => $removedFlag,
            'filename' => $fileNameSaved,
            'file_path' => $filePath,
            'reason' => $reason,
            'http_code' => $httpCode,
            'page_title' => $pageTitle,
            'final_url' => $finalUrl,
            'visual_hash' => $snapVisualHash,
            'baseline_snapshot_id' => $baselineSnapId,
            'similarity_pct' => $simPct,
            'comparison_status' => $cmpStatus,
            'comparison_notes' => $cmpNotes,
        ];
    }

    /**
     * Full automatic verification pipeline triggered when a deliverable is submitted or re-checked.
     */
    public static function verifyDeliverableNow(
        int $deliverableId,
        bool $attemptScreenshot = true,
        string $source = 'AUTO_SUBMIT',
        string $checkpointLabel = 'Hour 1 (Initial)',
        int $checkNumber = 1,
        ?int $verificationLogId = null,
        ?string $eventKey = null,
        int $actorId = 0
    ): array {
        if (!Database::isConnected() || $deliverableId <= 0) {
            return ['success' => false, 'error' => 'Database connection and deliverable required.'];
        }
        $d = Database::fetch(
            "SELECT d.*, c.brand_id, c.title AS campaign_title, c.status AS campaign_status
             FROM deliverables d
             INNER JOIN campaigns c ON d.campaign_id = c.id
             WHERE d.id = ? LIMIT 1",
            [$deliverableId]
        );
        if (!$d) {
            return ['success' => false, 'error' => 'Deliverable record not found.'];
        }

        $campaignId = (int)$d['campaign_id'];
        $brandId = (int)($d['brand_id'] ?? 0);
        $creatorId = (int)$d['creator_id'];
        $rawUrl = trim((string)$d['content_url']);
        $normInfo = self::normalizeContentUrl($rawUrl);
        $url = $normInfo['canonical_url'] !== '' ? $normInfo['canonical_url'] : $rawUrl;

        // Track job execution in verification_jobs
        Database::execute(
            "INSERT INTO verification_jobs (campaign_id, deliverable_id, job_type, status, attempts, scheduled_at, started_at)
             VALUES (?, ?, ?, 'RUNNING', 1, NOW(), NOW())",
            [$campaignId, $deliverableId, $source === 'CRON_WORKER' ? 'RETENTION_RECHECK' : 'INITIAL_VERIFY']
        );
        $jobId = (int)Database::lastInsertId();

        $probe = self::probeUrlAccessibility($url);
        $linkStatus = $probe['link_status'];
        $retentionStatus = $probe['retention_status'];
        $httpCode = $probe['http_code'];
        $summary = $probe['summary'];

        $snapRes = null;
        if ($attemptScreenshot && in_array($linkStatus, ['VERIFIED', 'INACCESSIBLE'], true)) {
            $evtKey = $eventKey ?: ($source . '_d' . $deliverableId . '_c' . $checkNumber . '_' . date('YmdHis'));
            $snapRes = self::capturePageScreenshot(
                $campaignId,
                $deliverableId,
                $creatorId,
                $url,
                $checkNumber,
                $checkpointLabel,
                $evtKey,
                $verificationLogId,
                (int)($httpCode ?? 0)
            );
            // Upgrade retention/link truth if headless browser confirmed removal or access — NEVER conflate HTTP 200 with visual capture!
            $snapOutcome = (string)($snapRes['capture_outcome'] ?? ($snapRes['capture_status'] ?? 'CAPTURE_UNAVAILABLE'));
            if (!empty($snapRes['removed'])) {
                $linkStatus = 'FAILED';
                $retentionStatus = 'REMOVED';
                $summary = $snapRes['reason'];
            } elseif (($snapRes['capture_status'] ?? '') === 'CAPTURED') {
                $linkStatus = 'VERIFIED';
                $retentionStatus = 'RETAINED';
                $httpCode = $snapRes['http_code'] ?: ($httpCode ?: 200);
                $summary = "HTTP {$httpCode} — URL accessible & genuine screenshot captured.";
            } elseif ($linkStatus === 'VERIFIED') {
                // HTTP 200 URL Accessible, but Playwright screenshot could NOT be captured
                $outcomeBadge = self::formatCaptureOutcomeBadge($snapRes['capture_status'] ?? 'CAPTURE_UNAVAILABLE', $snapOutcome, $linkStatus, false);
                $summary = "HTTP {$httpCode} — URL accessible, but screenshot unavailable ({$outcomeBadge['label']}). Manual fallback or Admin Review recommended.";
            } elseif ($linkStatus === 'INACCESSIBLE' && !empty($snapRes['reason'])) {
                $summary = $snapRes['reason'];
            }
        } elseif ($attemptScreenshot && $linkStatus === 'FAILED') {
            $evtKey = $eventKey ?: ($source . '_d' . $deliverableId . '_c' . $checkNumber . '_' . date('YmdHis'));
            $snapRes = self::capturePageScreenshot(
                $campaignId,
                $deliverableId,
                $creatorId,
                $url,
                $checkNumber,
                $checkpointLabel,
                $evtKey,
                $verificationLogId,
                (int)($httpCode ?? 404)
            );
        }

        // Persist normalized link_verification history record
        Database::execute(
            "INSERT INTO link_verifications
             (campaign_id, deliverable_id, creator_id, platform, submitted_url, final_url, link_status, http_status_code, ip_resolved, latency_ms, verification_source, summary, error_details)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $campaignId,
                $deliverableId,
                $creatorId,
                (string)$probe['platform'],
                substr($url, 0, 500),
                substr((string)($snapRes['final_url'] ?? $probe['final_url']), 0, 500),
                $linkStatus,
                $httpCode ?: null,
                $probe['resolved_ip'],
                (int)$probe['latency_ms'],
                in_array($source, ['AUTO_SUBMIT', 'MANUAL_RECHECK', 'CRON_WORKER', 'SYSTEM_PROBE'], true) ? $source : 'SYSTEM_PROBE',
                substr($summary, 0, 255),
                $probe['error_details'],
            ]
        );
        $lvId = (int)Database::lastInsertId();

        // Sync deliverable summary status columns
        $capSt = $snapRes['capture_status'] ?? ($linkStatus === 'INVALID_LINK' || $linkStatus === 'FAILED' ? 'CAPTURE_UNAVAILABLE' : 'PENDING');
        $capOut = $snapRes['capture_outcome'] ?? ($capSt === 'CAPTURED' ? 'CAPTURED' : ($linkStatus === 'VERIFIED' ? 'URL_ACCESSIBLE' : 'CAPTURE_UNAVAILABLE'));
        $capReason = $snapRes['reason'] ?? ($linkStatus === 'INVALID_LINK' ? 'Invalid URL format rejected before capture.' : null);
        $capDiagJson = !empty($snapRes['capture_diagnostics']) ? json_encode($snapRes['capture_diagnostics'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        Database::execute(
            "UPDATE deliverables
             SET canonical_url = ?, link_status = ?, link_http_code = ?, link_last_checked_at = NOW(), link_verification_summary = ?,
                 capture_status = ?, capture_outcome = ?, capture_reason = ?, capture_diagnostics = COALESCE(?, capture_diagnostics), retention_status = ?
             WHERE id = ?",
            [
                substr($url, 0, 500),
                $linkStatus,
                $httpCode ?: null,
                substr($summary, 0, 255),
                $capSt,
                $capOut,
                $capReason ? substr($capReason, 0, 255) : null,
                $capDiagJson,
                $retentionStatus,
                $deliverableId,
            ]
        );

        // Update matching verification_logs row if provided
        if ($verificationLogId) {
            $vlStatus = $linkStatus === 'VERIFIED' ? 'VERIFIED' : ($linkStatus === 'FAILED' || $linkStatus === 'INVALID_LINK' ? 'FAILED' : 'INCONCLUSIVE');
            Database::execute(
                "UPDATE verification_logs
                 SET executed_at = NOW(), status = ?, http_status_code = ?, ip_resolved = ?, response_time_ms = ?, response_summary = ?, error_details = ?
                 WHERE id = ?",
                [
                    $vlStatus,
                    $httpCode ?: null,
                    $probe['resolved_ip'],
                    (int)$probe['latency_ms'],
                    substr($summary, 0, 255),
                    $probe['error_details'],
                    $verificationLogId,
                ]
            );
        }

        // Finalize verification_jobs entry
        $jobStatus = $linkStatus === 'VERIFIED' ? 'COMPLETED' : ($linkStatus === 'INACCESSIBLE' ? 'UNAVAILABLE' : 'FAILED');
        Database::execute(
            "UPDATE verification_jobs SET status = ?, result_summary = ?, completed_at = NOW() WHERE id = ?",
            [$jobStatus, substr($summary, 0, 255), $jobId]
        );

        // Audit log & automatic workflow progression / exception routing (NEVER auto-release Stage 2 or Stage 3)
        if (class_exists('DemoDataService')) {
            if (in_array($linkStatus, ['INVALID_LINK', 'FAILED', 'INACCESSIBLE'], true) || $retentionStatus === 'REMOVED') {
                Database::execute(
                    "UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ? AND status NOT IN ('SETTLED', 'CANCELLED')",
                    [$campaignId]
                );
                if ($brandId > 0) {
                    DemoDataService::insertNotificationSafe(
                        $brandId,
                        'Content Verification Check Failed',
                        "{$checkpointLabel} check failed for '{$d['campaign_title']}' ({$linkStatus}). Final escrow payout remains held.",
                        'verification',
                        'brand.php?tab=verification'
                    );
                }
                DemoDataService::insertNotificationSafe(
                    $creatorId,
                    'Verification Issue Detected',
                    "{$checkpointLabel} check for '{$d['campaign_title']}' detected an issue ({$linkStatus}). Please review or resubmit.",
                    'verification',
                    'campaigns/view.php?id=' . $campaignId
                );
                DemoDataService::notifyAdmins(
                    'Retention Check Flagged Review Required',
                    "{$checkpointLabel} failed on '{$d['campaign_title']}' ({$linkStatus}) — Final escrow paused.",
                    'verification',
                    'admin.php?tab=campaigns&view_campaign_id=' . $campaignId
                );
            }
            DemoDataService::addAuditLog(
                'verification',
                $campaignId,
                'AUTO_VERIFICATION_' . $linkStatus,
                "Deliverable #{$deliverableId} ({$source}): Link={$linkStatus}, Capture={$capSt}, Retention={$retentionStatus} — {$summary}",
                $actorId ?: $creatorId
            );
            DemoDataService::syncCampaignMilestoneStatuses($campaignId);
        }

        return [
            'success' => true,
            'link_verification_id' => $lvId,
            'link_status' => $linkStatus,
            'retention_status' => $retentionStatus,
            'capture_status' => $capSt,
            'capture_outcome' => $capOut,
            'capture_reason' => $capReason,
            'canonical_url' => $url,
            'url_accessible' => ($linkStatus === 'VERIFIED'),
            'screenshot_captured' => ($capSt === 'CAPTURED' && !empty($snapRes['filename'])),
            'screenshot_filename' => $snapRes['filename'] ?? null,
            'visual_hash' => $snapRes['visual_hash'] ?? null,
            'similarity_pct' => $snapRes['similarity_pct'] ?? null,
            'comparison_status' => $snapRes['comparison_status'] ?? null,
            'comparison_notes' => $snapRes['comparison_notes'] ?? null,
            'http_code' => $httpCode,
            'resolved_ip' => $probe['resolved_ip'],
            'latency_ms' => (int)$probe['latency_ms'],
            'summary' => $summary,
        ];
    }

    /**
     * Brand, Admin, or Cron-initiated retention recheck comparing previous verification & capturing new evidence when appropriate.
     */
    public static function runRetentionRecheck(int $deliverableId, int $actorId, string $source = 'MANUAL_RECHECK', bool $captureNewScreenshot = true): array {
        if (!Database::isConnected() || $deliverableId <= 0) {
            return ['success' => false, 'error' => 'Database connection and deliverable required.'];
        }
        $d = Database::fetch(
            "SELECT d.*, c.brand_id, c.title AS campaign_title, c.status AS campaign_status
             FROM deliverables d
             INNER JOIN campaigns c ON d.campaign_id = c.id
             WHERE d.id = ? LIMIT 1",
            [$deliverableId]
        );
        if (!$d) {
            return ['success' => false, 'error' => 'Deliverable record not found.'];
        }
        $campaignId = (int)$d['campaign_id'];
        $hasHeldEscrow = (bool)Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1", [$campaignId]);
        if (!$hasHeldEscrow) {
            return ['success' => false, 'error' => 'Automated retention verification requires an active HELD escrow deposit first.'];
        }
        if (strtoupper((string)($d['brand_review_status'] ?? 'PENDING')) !== 'APPROVED') {
            return ['success' => false, 'error' => 'Automated retention verification starts strictly after Brand approves the submitted deliverable.'];
        }
        $collabId = !empty($d['collaboration_id']) ? (int)$d['collaboration_id'] : (class_exists('DemoDataService') ? DemoDataService::resolveCollaborationId($campaignId, (int)$d['creator_id']) : null);

        $prevLv = Database::fetch("SELECT link_status, http_status_code, checked_at FROM link_verifications WHERE deliverable_id = ? ORDER BY id DESC LIMIT 1", [$deliverableId]);
        $prevSnap = Database::fetch("SELECT id, capture_status, file_name FROM content_snapshots WHERE deliverable_id = ? ORDER BY id DESC LIMIT 1", [$deliverableId]);

        // Use next PENDING checkpoint (1..3) if available, otherwise sequential retention check (#4+)
        $targetLog = Database::fetch(
            "SELECT * FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) AND status = 'PENDING' ORDER BY check_number ASC LIMIT 1",
            [$deliverableId]
        );
        if ($targetLog) {
            $logId = (int)$targetLog['id'];
            $checkNum = (int)$targetLog['check_number'];
        } else {
            $maxChk = (int)(Database::fetch(
                "SELECT COALESCE(MAX(check_number), 0) AS mx FROM verification_logs WHERE deliverable_id = ? AND check_number < 99",
                [$deliverableId]
            )['mx'] ?? 0);
            $checkNum = max(1, $maxChk + 1);
            Database::execute(
                "INSERT INTO verification_logs (campaign_id, deliverable_id, collaboration_id, check_number, scheduled_at, status, response_summary)
                 VALUES (?, ?, ?, ?, NOW(), 'PENDING', 'Scheduled or manual retention recheck initiated.')",
                [$campaignId, $deliverableId, $collabId, $checkNum]
            );
            $logId = (int)Database::lastInsertId();
        }

        $chkLabel = self::checkpointLabelForNumber($checkNum);
        $evtKey = 'recheck_' . $checkNum . '_vl_' . $logId;

        $res = self::verifyDeliverableNow($deliverableId, $captureNewScreenshot, $source, $chkLabel, $checkNum, $logId, $evtKey, $actorId);

        // Compare against previous record and record clear summary
        $prevText = $prevLv ? strtoupper((string)$prevLv['link_status']) : 'NONE';
        $currRet = (string)($res['retention_status'] ?? 'UNAVAILABLE');
        $cmpNote = "Compared vs prior state ({$prevText}): Current retention={$currRet}.";
        if ($prevSnap && !empty($prevSnap['file_name'])) {
            $cmpNote .= " Prior snapshot #{$prevSnap['id']} archived for comparison.";
        }

        // Sync deliverable and campaign readiness states safely (never auto-release Stage 3 50% milestone)
        $verifiedCnt = (int)(Database::fetch(
            "SELECT COUNT(DISTINCT check_number) AS c FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) AND status = 'VERIFIED'",
            [$deliverableId]
        )['c'] ?? 0);
        $brandApproved = strtoupper((string)($d['brand_review_status'] ?? 'PENDING')) === 'APPROVED';

        if (($res['comparison_status'] ?? '') === 'VISUALLY_MODIFIED' && $currRet === 'RETAINED') {
            $simTxt = isset($res['similarity_pct']) ? ($res['similarity_pct'] . '%') : 'low';
            Database::execute(
                "UPDATE deliverables SET status = 'FLAGGED', current_check_count = ?, notes = ? WHERE id = ?",
                [$verifiedCnt, trim((string)($res['comparison_notes'] ?? $res['summary'])) . ' [Visual review required]', $deliverableId]
            );
            Database::execute(
                "UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ? AND status NOT IN ('SETTLED', 'CANCELLED')",
                [$campaignId]
            );
            if (class_exists('DemoDataService')) {
                DemoDataService::insertNotificationSafe(
                    (int)$d['brand_id'],
                    'Visual Content Modification Detected',
                    "{$chkLabel} screenshot diverged from baseline ({$simTxt} similarity) on '{$d['campaign_title']}'. Flagged for manual review.",
                    'verification',
                    'brand.php?tab=deliverables&campaign_id=' . $campaignId,
                    $campaignId
                );
                DemoDataService::notifyAdmins(
                    'Retention Visual Mismatch Flagged',
                    "Deliverable #{$deliverableId} for '{$d['campaign_title']}' showed visual divergence ({$simTxt}) vs baseline snapshot.",
                    'verification',
                    'admin.php?tab=campaigns&view_campaign_id=' . $campaignId,
                    $campaignId
                );
            }
        } elseif ($currRet === 'REMOVED' || ($res['link_status'] ?? '') === 'FAILED' || ($res['link_status'] ?? '') === 'INVALID_LINK') {
            Database::execute("UPDATE deliverables SET status = 'FAILED', current_check_count = ?, notes = ? WHERE id = ?", [$verifiedCnt, $res['summary'], $deliverableId]);
            Database::execute("UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ? AND status NOT IN ('SETTLED', 'CANCELLED')", [$campaignId]);
            if (class_exists('DemoDataService')) {
                DemoDataService::insertNotificationSafe(
                    (int)$d['brand_id'],
                    'Retention Verification Failed',
                    "{$chkLabel} failed for '{$d['campaign_title']}'. Final 50% escrow remains held for review.",
                    'verification',
                    'brand.php?tab=verification'
                );
                DemoDataService::insertNotificationSafe(
                    (int)$d['creator_id'],
                    'Retention Check Failed',
                    "{$chkLabel} for '{$d['campaign_title']}' failed ({$currRet}). Final escrow remains held.",
                    'verification',
                    'campaigns/view.php?id=' . $campaignId
                );
            }
        } elseif ($currRet === 'RETAINED' && $verifiedCnt >= 3) {
            Database::execute("UPDATE deliverables SET status = 'VERIFIED', current_check_count = 3, verification_completed_at = COALESCE(verification_completed_at, NOW()), notes = ? WHERE id = ?", [$res['summary'], $deliverableId]);
            if ($brandApproved) {
                $campFresh = Database::fetch("SELECT * FROM campaigns WHERE id = ? LIMIT 1", [$campaignId]);
                $delivFresh = Database::fetch("SELECT * FROM deliverables WHERE id = ? LIMIT 1", [$deliverableId]);
                $trackerFresh = class_exists('DemoDataService')
                    ? DemoDataService::computeRetentionTracker($campFresh ?: $d, $delivFresh ?: $d, DemoDataService::getVerificationLogs($campaignId))
                    : ['retention_completed' => true, 'has_violation' => false];
                if (!empty($trackerFresh['retention_completed']) && empty($trackerFresh['has_violation'])) {
                    Database::execute("UPDATE campaigns SET status = 'READY_FOR_RELEASE' WHERE id = ? AND status NOT IN ('SETTLED', 'CANCELLED', 'REVIEW_REQUIRED')", [$campaignId]);
                    if (class_exists('DemoDataService')) {
                        DemoDataService::insertNotificationSafe(
                            (int)$d['brand_id'],
                            'Final Escrow Eligible for Release',
                            "All 3 retention checks passed for '{$d['campaign_title']}'. You may now click Release Final Escrow.",
                            'escrow',
                            'brand.php?tab=escrow'
                        );
                        DemoDataService::insertNotificationSafe(
                            (int)$d['creator_id'],
                            'Retention Verification Completed',
                            "All 3 retention verification checks passed for '{$d['campaign_title']}'! Final payment is awaiting Brand release.",
                            'verification',
                            'escrow.php'
                        );
                        DemoDataService::notifyAdmins(
                            'Campaign Ready for Final Escrow Release',
                            "'{$d['campaign_title']}' passed all 3 retention checkpoints and is ready for Brand final escrow release.",
                            'verification',
                            'admin.php?tab=campaigns&view_campaign_id=' . $campaignId
                        );
                    }
                }
            }
        } elseif ($currRet === 'RETAINED') {
            Database::execute("UPDATE deliverables SET current_check_count = ?, status = IF(status = 'PENDING', 'VERIFYING', status), notes = ? WHERE id = ?", [$verifiedCnt, $res['summary'], $deliverableId]);
        } else {
            // UNAVAILABLE: record check without falsely marking content REMOVED
            Database::execute("UPDATE deliverables SET notes = ? WHERE id = ?", [$res['summary'], $deliverableId]);
        }

        if (class_exists('DemoDataService')) {
            DemoDataService::syncCampaignMilestoneStatuses($campaignId);
        }

        $res['comparison_note'] = $cmpNote;
        $res['check_number'] = $checkNum;
        $res['verification_log_id'] = $logId;
        return $res;
    }

    /**
     * Save manual fallback image screenshot into both verification_logs AND content_snapshots.
     */
    public static function recordManualFallbackSnapshot(
        int $campaignId,
        int $deliverableId,
        int $creatorId,
        string $filename,
        int $actorId,
        string $actorRole
    ): ?int {
        if (!Database::isConnected() || $deliverableId <= 0) {
            return null;
        }
        $abs = __DIR__ . '/../uploads/evidence/' . basename($filename);
        $info = is_file($abs) ? @getimagesize($abs) : false;
        $evtKey = 'manual_' . bin2hex(random_bytes(5));
        $dRow = Database::fetch("SELECT content_url, link_http_code FROM deliverables WHERE id = ? LIMIT 1", [$deliverableId]);

        Database::execute(
            "INSERT INTO content_snapshots
             (campaign_id, deliverable_id, creator_id, checkpoint_label, check_number, capture_source, capture_status, capture_outcome, failure_reason, capture_diagnostics, file_path, file_name, file_size, mime_type, event_key, final_url, http_status_code)
             VALUES (?, ?, ?, ?, 99, 'MANUAL_FALLBACK', 'CAPTURED', 'CAPTURED', ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $campaignId,
                $deliverableId,
                $creatorId,
                'Manual Fallback (' . ucfirst($actorRole) . ')',
                'Manual fallback evidence uploaded.',
                json_encode(['source' => 'MANUAL_FALLBACK', 'uploaded_by_role' => $actorRole, 'uploaded_by_id' => $actorId]),
                'uploads/evidence/' . basename($filename),
                basename($filename),
                is_file($abs) ? (int)filesize($abs) : null,
                $info['mime'] ?? 'image/png',
                $evtKey,
                substr((string)($dRow['content_url'] ?? ''), 0, 500),
                !empty($dRow['link_http_code']) ? (int)$dRow['link_http_code'] : null,
            ]
        );
        $snapId = (int)Database::lastInsertId();
        Database::execute(
            "UPDATE deliverables SET capture_status = 'CAPTURED', capture_outcome = 'CAPTURED', capture_reason = 'Manual fallback evidence uploaded.' WHERE id = ?",
            [$deliverableId]
        );
        return $snapId;
    }

    /**
     * Query role-scoped link verification records (Brand, Creator, or Admin).
     */
    public static function getLinkVerifications(?int $brandId = null, ?int $creatorId = null): array {
        if (!Database::isConnected()) {
            return [];
        }
        $sql = "SELECT d.id AS deliverable_id, d.campaign_id, d.creator_id, d.content_url, d.canonical_url, d.platform,
                       d.status AS deliverable_status, d.link_status, d.link_http_code, d.link_last_checked_at,
                       d.link_verification_summary, d.capture_status, d.capture_outcome, d.capture_reason, d.capture_diagnostics, d.retention_status, d.submitted_at,
                       c.title AS campaign_title, c.status AS campaign_status,
                       cr.name AS creator_name, cr.handle AS creator_handle,
                       b.name AS brand_name,
                       (SELECT lv.final_url FROM link_verifications lv WHERE lv.deliverable_id = d.id ORDER BY lv.id DESC LIMIT 1) AS final_url,
                       (SELECT lv.latency_ms FROM link_verifications lv WHERE lv.deliverable_id = d.id ORDER BY lv.id DESC LIMIT 1) AS latency_ms,
                       (SELECT lv.verification_source FROM link_verifications lv WHERE lv.deliverable_id = d.id ORDER BY lv.id DESC LIMIT 1) AS verification_source,
                       (SELECT lv.ip_resolved FROM link_verifications lv WHERE lv.deliverable_id = d.id ORDER BY lv.id DESC LIMIT 1) AS ip_resolved,
                       (SELECT COUNT(*) FROM link_verifications lv WHERE lv.deliverable_id = d.id) AS total_link_checks,
                       (SELECT COUNT(*) FROM content_snapshots cs WHERE cs.deliverable_id = d.id AND cs.capture_status = 'CAPTURED') AS total_snapshots_captured
                FROM deliverables d
                INNER JOIN campaigns c ON d.campaign_id = c.id
                INNER JOIN users cr ON d.creator_id = cr.id
                LEFT JOIN users b ON c.brand_id = b.id
                WHERE 1=1";
        $params = [];
        if ($brandId !== null) {
            $sql .= " AND c.brand_id = ?";
            $params[] = $brandId;
        }
        if ($creatorId !== null) {
            $sql .= " AND d.creator_id = ?";
            $params[] = $creatorId;
        }
        $sql .= " ORDER BY COALESCE(d.link_last_checked_at, d.submitted_at) DESC, d.id DESC";
        $rows = Database::query($sql, $params);
        $prefix = rtrim(defined('BASE_URL') ? BASE_URL : '', '/');
        foreach ($rows as &$r) {
            $did = (int)$r['deliverable_id'];
            $r['link_history'] = Database::query(
                "SELECT * FROM link_verifications WHERE deliverable_id = ? ORDER BY id DESC LIMIT 15",
                [$did]
            );
            // Verify real screenshot files exist on disk before permitting CAPTURED badge or View Snapshot action
            $capCandidates = Database::query(
                "SELECT id, checkpoint_label, check_number, file_name, captured_at, http_status_code, capture_status
                 FROM content_snapshots
                 WHERE deliverable_id = ? AND capture_status = 'CAPTURED'
                 ORDER BY captured_at DESC, id DESC",
                [$did]
            );
            $validCount = 0;
            $latestSnap = null;
            foreach ($capCandidates as $cand) {
                $fn = (string)($cand['file_name'] ?? '');
                if (self::resolveValidSnapshotFile($fn) !== null) {
                    $validCount++;
                    if ($latestSnap === null) {
                        $snapRoute = $brandId !== null
                            ? ($prefix . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($fn))
                            : ($creatorId !== null
                                ? ($prefix . '/campaigns/index.php?snapshot_file=' . urlencode($fn))
                                : ($prefix . '/admin.php?tab=verification&evidence_file=' . urlencode($fn)));
                        $latestSnap = [
                            'record_id' => (int)$cand['id'],
                            'stage' => (string)($cand['checkpoint_label'] ?: self::checkpointLabelForNumber((int)$cand['check_number'])),
                            'check_number' => (int)$cand['check_number'],
                            'filename' => $fn,
                            'image_url' => $snapRoute,
                            'download_url' => $snapRoute . '&download=1',
                            'http_code' => !empty($cand['http_status_code']) ? (int)$cand['http_status_code'] : null,
                            'captured_at' => (string)$cand['captured_at'],
                            'captured_at_formatted' => !empty($cand['captured_at']) ? date('M d, Y H:i', strtotime((string)$cand['captured_at'])) : '—',
                        ];
                    }
                }
            }
            $r['total_snapshots_captured'] = $validCount;
            $r['has_valid_snapshot'] = $validCount > 0 && $latestSnap !== null;
            $r['latest_snapshot'] = $latestSnap;
            $curCapSt = strtoupper((string)($r['capture_status'] ?? 'PENDING'));
            if ($validCount > 0) {
                $r['capture_status'] = 'CAPTURED';
                $r['capture_outcome'] = 'CAPTURED';
            } elseif ($curCapSt === 'CAPTURED') {
                $r['capture_status'] = 'CAPTURE_UNAVAILABLE';
                $r['capture_outcome'] = 'CAPTURE_UNAVAILABLE';
                $r['capture_reason'] = 'Screenshot file unavailable or missing on server.';
            }
            $r['capture_state_meta'] = self::formatCaptureOutcomeBadge(
                $r['capture_status'],
                $r['capture_outcome'] ?? null,
                $r['link_status'] ?? null,
                $r['has_valid_snapshot']
            );
            $r['url_accessible'] = ($r['capture_state_meta']['url_accessible'] ?? false);
            $r['screenshot_captured'] = ($r['capture_state_meta']['screenshot_captured'] ?? false);
        }
        return $rows;
    }

    /**
     * Query role-scoped content snapshots with complete history per deliverable.
     */
    public static function getContentSnapshotsOverview(?int $brandId = null, ?int $creatorId = null, string $baseUrl = ''): array {
        if (!Database::isConnected()) {
            return ['summary' => ['total_deliverables' => 0, 'total_captured' => 0, 'capture_unavailable' => 0], 'items' => [], 'all_snapshots' => []];
        }
        $prefix = rtrim($baseUrl !== '' ? $baseUrl : (defined('BASE_URL') ? BASE_URL : ''), '/');
        $sql = "SELECT d.id AS deliverable_id, d.campaign_id, d.creator_id, d.content_url, d.canonical_url, d.platform,
                       d.capture_status, d.capture_outcome, d.capture_reason, d.capture_diagnostics, d.link_status, d.retention_status, d.submitted_at,
                       c.title AS campaign_title, c.status AS campaign_status,
                       cr.name AS creator_name, cr.handle AS creator_handle,
                       b.name AS brand_name
                FROM deliverables d
                INNER JOIN campaigns c ON d.campaign_id = c.id
                INNER JOIN users cr ON d.creator_id = cr.id
                LEFT JOIN users b ON c.brand_id = b.id
                WHERE 1=1";
        $params = [];
        if ($brandId !== null) {
            $sql .= " AND c.brand_id = ?";
            $params[] = $brandId;
        }
        if ($creatorId !== null) {
            $sql .= " AND d.creator_id = ?";
            $params[] = $creatorId;
        }
        $sql .= " ORDER BY d.submitted_at DESC, d.id DESC";
        $delivs = Database::query($sql, $params);

        $summary = ['total_deliverables' => count($delivs), 'total_captured' => 0, 'capture_unavailable' => 0];
        $items = [];
        $allFlat = [];

        foreach ($delivs as $d) {
            $did = (int)$d['deliverable_id'];
            $snaps = Database::query(
                "SELECT * FROM content_snapshots WHERE deliverable_id = ? ORDER BY captured_at DESC, id DESC",
                [$did]
            );
            $history = [];
            foreach ($snaps as $sn) {
                $fname = (string)($sn['file_name'] ?? '');
                $hasFile = self::resolveValidSnapshotFile($fname) !== null;
                $effCapStatus = (string)$sn['capture_status'];
                $effReason = (string)($sn['failure_reason'] ?? '');
                if ($effCapStatus === 'CAPTURED' && !$hasFile) {
                    $effCapStatus = 'CAPTURE_UNAVAILABLE';
                    $effReason = 'Screenshot file missing or inaccessible on server.';
                }
                $streamPath = $brandId !== null
                    ? ($prefix . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($fname))
                    : ($creatorId !== null
                        ? ($prefix . '/campaigns/index.php?snapshot_file=' . urlencode($fname))
                        : ($prefix . '/admin.php?tab=verification&evidence_file=' . urlencode($fname)));

                $entry = [
                    'record_id' => (int)$sn['id'],
                    'campaign_id' => (int)$sn['campaign_id'],
                    'deliverable_id' => $did,
                    'creator_id' => (int)$sn['creator_id'],
                    'campaign_title' => (string)$d['campaign_title'],
                    'creator_name' => (string)$d['creator_name'],
                    'creator_handle' => (string)($d['creator_handle'] ?? ''),
                    'platform' => (string)$d['platform'],
                    'content_url' => (string)$d['content_url'],
                    'stage' => (string)($sn['checkpoint_label'] ?: self::checkpointLabelForNumber((int)$sn['check_number'])),
                    'check_number' => (int)$sn['check_number'],
                    'capture_source' => (string)$sn['capture_source'],
                    'capture_status' => $effCapStatus,
                    'capture_outcome' => $hasFile && $effCapStatus === 'CAPTURED'
                        ? 'CAPTURED'
                        : (string)($sn['capture_outcome'] ?? ($effCapStatus === 'CAPTURED' ? 'CAPTURE_UNAVAILABLE' : $effCapStatus)),
                    'capture_diagnostics' => (string)($sn['capture_diagnostics'] ?? ''),
                    'failure_reason' => $effReason,
                    'filename' => $hasFile ? $fname : null,
                    'image_url' => $hasFile ? $streamPath : null,
                    'download_url' => $hasFile ? ($streamPath . '&download=1') : null,
                    'page_title' => (string)($sn['page_title'] ?? ''),
                    'http_code' => !empty($sn['http_status_code']) ? (int)$sn['http_status_code'] : null,
                    'visual_hash' => $sn['visual_hash'] ?? null,
                    'baseline_snapshot_id' => !empty($sn['baseline_snapshot_id']) ? (int)$sn['baseline_snapshot_id'] : null,
                    'similarity_pct' => isset($sn['similarity_pct']) && $sn['similarity_pct'] !== null ? (float)$sn['similarity_pct'] : null,
                    'comparison_status' => $sn['comparison_status'] ?? null,
                    'comparison_notes' => $sn['comparison_notes'] ?? null,
                    'captured_at' => (string)$sn['captured_at'],
                    'captured_at_formatted' => !empty($sn['captured_at']) ? date('M d, Y H:i', strtotime((string)$sn['captured_at'])) : '—',
                ];
                $history[] = $entry;
                $allFlat[] = $entry;
                if ($effCapStatus === 'CAPTURED' && $hasFile) {
                    $summary['total_captured']++;
                } elseif ($effCapStatus !== 'CAPTURED') {
                    $summary['capture_unavailable']++;
                }
            }
            $latest = $history[0] ?? null;
            $capturedList = array_values(array_filter($history, fn($h) => !empty($h['image_url'])));
            $latestCaptured = $capturedList[0] ?? null;
            $rowCapStatus = (string)($d['capture_status'] ?? ($latestCaptured ? 'CAPTURED' : 'PENDING'));
            $rowCapOutcome = (string)($d['capture_outcome'] ?? ($latest['capture_outcome'] ?? ($latestCaptured ? 'CAPTURED' : 'PENDING')));
            if ($rowCapStatus === 'CAPTURED' && !$latestCaptured) {
                $rowCapStatus = 'CAPTURE_UNAVAILABLE';
                $rowCapOutcome = 'CAPTURE_UNAVAILABLE';
            }
            $rowCapMeta = self::formatCaptureOutcomeBadge($rowCapStatus, $rowCapOutcome, (string)($d['link_status'] ?? 'PENDING'), $latestCaptured !== null);

            $items[] = [
                'deliverable_id' => $did,
                'campaign_id' => (int)$d['campaign_id'],
                'campaign_title' => (string)$d['campaign_title'],
                'creator_id' => (int)$d['creator_id'],
                'creator_name' => (string)$d['creator_name'],
                'creator_handle' => (string)($d['creator_handle'] ?? ''),
                'platform' => (string)$d['platform'],
                'content_url' => (string)$d['content_url'],
                'canonical_url' => (string)($d['canonical_url'] ?? $d['content_url']),
                'capture_status' => $rowCapStatus,
                'capture_outcome' => $rowCapMeta['key'],
                'capture_state_meta' => $rowCapMeta,
                'capture_reason' => $rowCapStatus === 'CAPTURE_UNAVAILABLE' && !$latestCaptured
                    ? (($latest['failure_reason'] ?? '') ?: 'Screenshot file missing or unavailable.')
                    : (string)($d['capture_reason'] ?? ($latest['failure_reason'] ?? '')),
                'capture_diagnostics' => (string)($d['capture_diagnostics'] ?? ($latest['capture_diagnostics'] ?? '')),
                'link_status' => (string)($d['link_status'] ?? 'PENDING'),
                'retention_status' => (string)($d['retention_status'] ?? 'PENDING'),
                'snapshot_count' => count($capturedList),
                'total_attempts' => count($history),
                'latest_snapshot' => $latestCaptured,
                'latest_attempt' => $latest,
                'capture_history' => $history,
            ];
        }

        return [
            'summary' => $summary,
            'items' => $items,
            'all_snapshots' => $allFlat,
            'instagram_graph_status' => class_exists('InstagramGraphService') ? InstagramGraphService::getIntegrationStatus() : null,
        ];
    }

    /**
     * Format canonical Link Verification status labels & badge keys.
     */
    public static function formatLinkStatusBadge(string $status): array {
        return match (strtoupper(trim($status))) {
            'VERIFIED' => ['label' => 'Verified', 'badge' => 'approved'],
            'INVALID_LINK' => ['label' => 'Invalid Link', 'badge' => 'rejected'],
            'INACCESSIBLE' => ['label' => 'Inaccessible', 'badge' => 'warning'],
            'FAILED' => ['label' => 'Verification Failed', 'badge' => 'rejected'],
            default => ['label' => 'Verification Pending', 'badge' => 'pending'],
        };
    }

    /**
     * Build structured 3-Stage Screenshot History & Retention Comparison data for Admin Inspect / View Snapshot.
     * Stages: 1 = Initial Snapshot, 2 = 12-Hour Snapshot, 3 = 24-Hour Snapshot (+ older/additional captures preserved).
     */
    public static function getThreeStageDeliverableDetails(int $deliverableId, array $vLogs, array $campSnaps): array {
        $logsByChk = [];
        foreach ($vLogs as $vl) {
            $cn = (int)($vl['check_number'] ?? 0);
            if ($cn >= 1 && $cn <= 3 && !isset($logsByChk[$cn])) {
                $logsByChk[$cn] = $vl;
            }
        }
        $snapsByChk = [1 => [], 2 => [], 3 => []];
        $olderSnaps = [];
        foreach ($campSnaps as $sn) {
            $cn = (int)($sn['check_number'] ?? 0);
            if (in_array($cn, [1, 2, 3], true)) {
                $snapsByChk[$cn][] = $sn;
            } else {
                $olderSnaps[] = $sn;
            }
        }

        $stages = [];
        $capturable = [];
        $nowTs = time();
        $stageDefs = [
            1 => ['key' => 'initial', 'title' => 'Initial Snapshot', 'subtitle' => 'Checkpoint 1 — Immediate capture after link check'],
            2 => ['key' => 'hour_12', 'title' => '12-Hour Snapshot', 'subtitle' => 'Checkpoint 2 — Scheduled automated capture at +12h'],
            3 => ['key' => 'hour_24', 'title' => '24-Hour Snapshot', 'subtitle' => 'Checkpoint 3 — Final automated retention capture at +24h'],
        ];

        foreach ($stageDefs as $chkNum => $meta) {
            $log = $logsByChk[$chkNum] ?? null;
            $chkSnaps = $snapsByChk[$chkNum] ?? [];
            $validSnap = null;
            $latestAttempt = $chkSnaps[0] ?? null;
            foreach ($chkSnaps as $cs) {
                if (($cs['capture_status'] ?? '') === 'CAPTURED' && !empty($cs['image_url'])) {
                    $validSnap = $cs;
                    break;
                }
            }
            $primary = $validSnap ?: $latestAttempt;
            $logSt = strtoupper((string)($log['status'] ?? 'PENDING'));
            $schedAt = $log['scheduled_at'] ?? null;
            $execAt = $log['executed_at'] ?? null;
            $schedTs = !empty($schedAt) ? strtotime((string)$schedAt) : false;

            $capStatus = $validSnap ? 'CAPTURED' : strtoupper((string)($primary['capture_status'] ?? ($logSt === 'FAILED' ? 'FAILED' : 'PENDING')));
            $capOutcome = $validSnap ? 'CAPTURED' : strtoupper((string)($primary['capture_outcome'] ?? $capStatus));
            if ($capStatus === 'CAPTURED' && (!$validSnap || empty($validSnap['image_url']))) {
                $capStatus = 'CAPTURE_UNAVAILABLE';
                $capOutcome = 'CAPTURE_UNAVAILABLE';
            }

            $linkAvail = 'PENDING';
            if ($logSt === 'VERIFIED') {
                $linkAvail = 'VERIFIED';
            } elseif ($logSt === 'FAILED') {
                $linkAvail = 'FAILED';
            } elseif ($logSt === 'INCONCLUSIVE') {
                $linkAvail = 'INACCESSIBLE';
            }

            $scheduleState = 'PENDING';
            if ($validSnap && $logSt === 'VERIFIED') {
                $scheduleState = 'COMPLETED';
            } elseif ($capStatus === 'FAILED' || $linkAvail === 'FAILED') {
                $scheduleState = 'FAILED';
            } elseif ($capStatus === 'CAPTURE_UNAVAILABLE' || $linkAvail === 'INACCESSIBLE') {
                $scheduleState = 'UNAVAILABLE';
            } elseif ($logSt === 'PENDING' && $schedTs && $schedTs < ($nowTs - 900)) {
                $scheduleState = 'MISSED';
            } elseif ($logSt === 'PENDING' && $schedTs && $schedTs > $nowTs) {
                $scheduleState = 'SCHEDULED';
            } elseif ($logSt === 'VERIFIED' && !$validSnap) {
                // Never mark checkpoint capture-completed without a real screenshot saved
                $scheduleState = 'NO_SCREENSHOT';
            }

            $httpCode = !empty($primary['http_code']) ? (int)$primary['http_code'] : (!empty($log['http_status_code']) ? (int)$log['http_status_code'] : null);
            $capturedAtFmt = $validSnap ? ($validSnap['captured_at_formatted'] ?? '—') : ($primary['captured_at_formatted'] ?? ($execAt ? date('M d, Y H:i', strtotime((string)$execAt)) : 'Pending'));

            $stageObj = [
                'check_number' => $chkNum,
                'key' => $meta['key'],
                'title' => $meta['title'],
                'subtitle' => $meta['subtitle'],
                'schedule_state' => $scheduleState,
                'checkpoint_completed' => ($validSnap !== null && $logSt === 'VERIFIED'),
                'link_status' => $linkAvail,
                'capture_status' => $capStatus,
                'capture_outcome' => $capOutcome,
                'capture_state_meta' => self::formatCaptureOutcomeBadge($capStatus, $capOutcome, $linkAvail, $validSnap !== null),
                'http_code' => $httpCode,
                'scheduled_at_formatted' => !empty($schedAt) ? date('M d, Y H:i', strtotime((string)$schedAt)) : '—',
                'captured_at_formatted' => $capturedAtFmt,
                'failure_reason' => (string)($primary['failure_reason'] ?? ($log['error_details'] ?? ($scheduleState === 'MISSED' ? 'Scheduled check window passed and awaits worker run.' : ''))),
                'summary' => (string)($log['summary'] ?? ''),
                'record_id' => $primary['record_id'] ?? null,
                'filename' => $validSnap['filename'] ?? null,
                'image_url' => $validSnap['image_url'] ?? null,
                'download_url' => $validSnap['download_url'] ?? null,
                'attempts_count' => count($chkSnaps),
            ];
            $stages[] = $stageObj;
            if (!empty($validSnap['image_url'])) {
                $capturable[] = [
                    'option_key' => 'stage_' . $chkNum . '_r' . (int)$validSnap['record_id'],
                    'label' => $meta['title'] . ' (' . $capturedAtFmt . ')',
                    'stage' => $meta['title'],
                    'check_number' => $chkNum,
                    'record_id' => (int)$validSnap['record_id'],
                    'captured_at_formatted' => $capturedAtFmt,
                    'link_status' => $linkAvail,
                    'http_code' => $httpCode,
                    'capture_status' => 'CAPTURED',
                    'image_url' => $validSnap['image_url'],
                    'download_url' => $validSnap['download_url'],
                ];
            }
        }

        // Include any additional/older snapshots (Retention Check #4+, Manual Fallback) in comparison options
        foreach ($olderSnaps as $os) {
            if (!empty($os['image_url'])) {
                $capturable[] = [
                    'option_key' => 'hist_r' . (int)$os['record_id'],
                    'label' => ($os['stage'] ?? 'Snapshot') . ' (' . ($os['captured_at_formatted'] ?? '—') . ')',
                    'stage' => (string)($os['stage'] ?? 'Snapshot'),
                    'check_number' => (int)($os['check_number'] ?? 0),
                    'record_id' => (int)$os['record_id'],
                    'captured_at_formatted' => (string)($os['captured_at_formatted'] ?? '—'),
                    'link_status' => 'CAPTURED',
                    'http_code' => $os['http_code'] ?? null,
                    'capture_status' => 'CAPTURED',
                    'image_url' => $os['image_url'],
                    'download_url' => $os['download_url'],
                ];
            }
        }

        $s1 = $stages[0];
        $s2 = $stages[1];
        $s3 = $stages[2];
        $hasFailureOrRemoval = in_array('FAILED', [$s1['link_status'], $s2['link_status'], $s3['link_status']], true)
            || in_array('MISSED', [$s1['schedule_state'], $s2['schedule_state'], $s3['schedule_state']], true)
            || in_array('FAILED', [$s1['capture_status'], $s2['capture_status'], $s3['capture_status']], true);
        $allThreeCaptured = $s1['checkpoint_completed'] && $s2['checkpoint_completed'] && $s3['checkpoint_completed'];

        $notes = [];
        if ($s2['schedule_state'] === 'SCHEDULED') {
            $notes[] = '12-Hour Snapshot is scheduled automatically for ' . $s2['scheduled_at_formatted'] . '.';
        } elseif ($s2['schedule_state'] === 'MISSED') {
            $notes[] = '12-Hour Snapshot missed its scheduled window (' . $s2['scheduled_at_formatted'] . ') — trigger worker or recheck.';
        } elseif ($s2['link_status'] === 'FAILED') {
            $notes[] = '12-Hour vs Initial: Content became unavailable or was removed.';
        } elseif ($s2['checkpoint_completed'] && $s1['checkpoint_completed']) {
            $notes[] = '12-Hour vs Initial: Content remained live and screenshot verified.';
        } elseif ($s2['capture_status'] !== 'CAPTURED' && $s2['schedule_state'] !== 'PENDING' && $s2['schedule_state'] !== 'SCHEDULED') {
            $notes[] = '12-Hour Snapshot has no saved screenshot (' . $s2['capture_status'] . ').';
        }

        if ($s3['schedule_state'] === 'SCHEDULED') {
            $notes[] = '24-Hour Snapshot is scheduled automatically for ' . $s3['scheduled_at_formatted'] . '.';
        } elseif ($s3['schedule_state'] === 'MISSED') {
            $notes[] = '24-Hour Snapshot missed its scheduled window (' . $s3['scheduled_at_formatted'] . ').';
        } elseif ($s3['link_status'] === 'FAILED') {
            $notes[] = '24-Hour vs Previous Captures: Content removed or inaccessible at 24h mark.';
        } elseif ($allThreeCaptured) {
            $notes[] = '24-Hour vs Initial & 12-Hour: Content stayed continuously online across the full 24h window.';
        }

        return [
            'stages' => $stages,
            'older_snapshots' => $olderSnaps,
            'capturable_snapshots' => $capturable,
            'comparison' => [
                'overall_status' => $allThreeCaptured ? 'RETAINED_ALL_3' : ($hasFailureOrRemoval ? 'ALERT_OR_FAILURE' : 'IN_PROGRESS'),
                'headline' => $allThreeCaptured
                    ? 'Continuously Retained Across All 3 Checkpoints'
                    : ($hasFailureOrRemoval ? 'Retention Alert: Missing Content, Missed Check, or Capture Failure' : 'Scheduled 3-Stage Retention Monitoring In Progress'),
                'notes' => $notes,
                'can_compare_side_by_side' => count($capturable) >= 2,
                'completed_stages' => count(array_filter($stages, fn($st) => $st['checkpoint_completed'])),
            ],
        ];
    }

    /**
     * Enqueue a background Playwright capture job and launch it non-blocking via CLI worker.
     */
    public static function enqueueBackgroundScreenshotJob(int $campaignId, int $deliverableId, int $checkNumber = 1, ?int $verificationLogId = null): int {
        if (!Database::isConnected() || $campaignId <= 0 || $deliverableId <= 0) {
            return 0;
        }
        Database::execute(
            "INSERT INTO verification_jobs (campaign_id, deliverable_id, job_type, status, scheduled_at)
             VALUES (?, ?, 'SCREENSHOT_CAPTURE', 'PENDING', NOW())",
            [$campaignId, $deliverableId]
        );
        $jobId = (int)Database::lastInsertId();
        $worker = realpath(__DIR__ . '/../cli/run_retention_worker.php');
        if ($worker && is_file($worker) && function_exists('popen')) {
            $phpBin = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
            $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($worker)
                . ' --deliverable-id=' . (int)$deliverableId
                . ' --job-id=' . $jobId
                . ' --check-number=' . max(0, $checkNumber)
                . ($verificationLogId ? (' --log-id=' . (int)$verificationLogId) : '')
                . ' --capture-only';
            if (stripos(PHP_OS, 'WIN') === 0) {
                @pclose(@popen('start "" /B ' . $cmd . ' > NUL 2>&1', 'r'));
            } else {
                @pclose(@popen($cmd . ' > /dev/null 2>&1 &', 'r'));
            }
        }
        return $jobId;
    }

    /**
     * Process due verification jobs & pending scheduled retention checks (executed by CLI cron worker).
     * Automatically captures 12-Hour and 24-Hour snapshots as separate records without manual clicks.
     */
    public static function runScheduledWorker(bool $forceAll = false, ?int $onlyDeliverableId = null): array {
        if (!Database::isConnected()) {
            return ['processed' => 0, 'captured' => 0, 'unavailable' => 0, 'failed' => 0];
        }
        $stats = ['processed' => 0, 'captured' => 0, 'unavailable' => 0, 'failed' => 0, 'details' => []];

        // 1. Capture any due or missing Checkpoint 1 (Initial Snapshot) where link passed before async capture completed
        $dueCapSql = "SELECT vl.deliverable_id
                      FROM verification_logs vl
                      INNER JOIN deliverables d ON vl.deliverable_id = d.id
                      WHERE vl.check_number = 1
                        AND vl.status = 'VERIFIED'
                        AND UPPER(COALESCE(d.brand_review_status, 'PENDING')) = 'APPROVED'
                        AND d.link_status IN ('VERIFIED', 'INACCESSIBLE')
                        AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = vl.campaign_id AND et.status = 'HELD')
                        AND NOT EXISTS (
                            SELECT 1 FROM content_snapshots cs
                            WHERE cs.deliverable_id = vl.deliverable_id AND cs.check_number = 1 AND cs.capture_status = 'CAPTURED'
                        )
                        AND NOT EXISTS (
                            SELECT 1 FROM verification_jobs vj
                            WHERE vj.deliverable_id = vl.deliverable_id AND vj.job_type = 'SCREENSHOT_CAPTURE'
                              AND vj.status IN ('PENDING', 'RUNNING')
                              AND vj.scheduled_at >= DATE_SUB(NOW(), INTERVAL 90 SECOND)
                        )";
        $dueCapParams = [];
        if ($onlyDeliverableId !== null) {
            $dueCapSql .= " AND vl.deliverable_id = ?";
            $dueCapParams[] = $onlyDeliverableId;
        }
        $dueCapSql .= " ORDER BY vl.deliverable_id ASC LIMIT 10";
        foreach (Database::query($dueCapSql, $dueCapParams) as $c1Row) {
            $did1 = (int)$c1Row['deliverable_id'];
            $dObj = Database::fetch("SELECT campaign_id, creator_id, content_url, link_http_code FROM deliverables WHERE id = ? LIMIT 1", [$did1]);
            $v1Obj = Database::fetch("SELECT id FROM verification_logs WHERE deliverable_id = ? AND check_number = 1 ORDER BY id DESC LIMIT 1", [$did1]);
            if ($dObj && $v1Obj) {
                $cRes = self::capturePageScreenshot(
                    (int)$dObj['campaign_id'],
                    $did1,
                    (int)$dObj['creator_id'],
                    (string)$dObj['content_url'],
                    1,
                    self::checkpointLabelForNumber(1),
                    'ckpt_d' . $did1 . '_c1_vl' . (int)$v1Obj['id'],
                    (int)$v1Obj['id'],
                    (int)($dObj['link_http_code'] ?? 0)
                );
                if (($cRes['capture_status'] ?? '') === 'CAPTURED' && empty($cRes['duplicate'])) {
                    $stats['processed']++;
                    $stats['captured']++;
                }
            }
        }

        // 2. Process scheduled pending checkpoints (Check 1, Check 2 = 12-Hour, Check 3 = 24-Hour) ONLY after Brand approval + HELD escrow
        $sql = "SELECT vl.deliverable_id, vl.check_number
                FROM verification_logs vl
                INNER JOIN deliverables d ON vl.deliverable_id = d.id
                WHERE vl.check_number IN (1, 2, 3)
                  AND vl.status = 'PENDING'
                  AND UPPER(COALESCE(d.brand_review_status, 'PENDING')) = 'APPROVED'
                  AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = vl.campaign_id AND et.status = 'HELD')";
        $params = [];
        if (!$forceAll) {
            $sql .= " AND vl.scheduled_at <= NOW()";
        }
        if ($onlyDeliverableId !== null) {
            $sql .= " AND vl.deliverable_id = ?";
            $params[] = $onlyDeliverableId;
        }
        $sql .= " ORDER BY vl.scheduled_at ASC, vl.check_number ASC LIMIT 25";

        $dueRows = Database::query($sql, $params);
        foreach ($dueRows as $row) {
            $did = (int)$row['deliverable_id'];
            $res = self::runRetentionRecheck($did, 0, 'CRON_WORKER', true);
            $stats['processed']++;
            if (($res['capture_status'] ?? '') === 'CAPTURED') {
                $stats['captured']++;
            }
            if (($res['retention_status'] ?? '') === 'UNAVAILABLE') {
                $stats['unavailable']++;
            } elseif (($res['retention_status'] ?? '') === 'REMOVED') {
                $stats['failed']++;
            }
            $stats['details'][] = [
                'deliverable_id' => $did,
                'check_number' => (int)$row['check_number'],
                'link_status' => $res['link_status'] ?? 'PENDING',
                'capture_status' => $res['capture_status'] ?? 'PENDING',
                'retention_status' => $res['retention_status'] ?? 'PENDING',
                'summary' => $res['summary'] ?? '',
            ];
        }
        return $stats;
    }
}
