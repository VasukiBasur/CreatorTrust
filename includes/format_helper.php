<?php
/**
 * CreatorTrust — Indian Rupee (INR) & Numerical Formatting Helper
 * 
 * Implements standard Indian numbering system formatting:
 * e.g., 45000 -> ₹45,000.00
 *       150000 -> ₹1,50,000.00 (1.5 Lakh)
 *       1000000 -> ₹10,00,000.00 (10 Lakhs)
 *       10000000 -> ₹1,00,00,000.00 (1 Crore)
 */

if (!function_exists('formatINR')) {
    /**
     * Format a numerical amount in Indian Rupees with proper Lakh/Crore grouping.
     * 
     * @param float|int|string|null $amount
     * @param bool $showDecimals Whether to append .00 decimals (defaults to true)
     * @param bool $withSymbol Whether to prefix with ₹ symbol (defaults to true)
     * @return string Formatted string, e.g. "₹45,000.00"
     */
    function formatINR($amount, bool $showDecimals = true, bool $withSymbol = true): string {
        $val = (float)($amount ?? 0);
        $isNegative = $val < 0;
        $val = abs($val);

        if ($showDecimals) {
            $formatted = sprintf("%.2f", $val);
            $parts = explode('.', $formatted);
            $intPart = $parts[0];
            $decimalPart = '.' . $parts[1];
        } else {
            $intPart = (string)round($val);
            $decimalPart = '';
        }

        // Indian numbering grouping: last 3 digits, then groups of 2 digits
        if (strlen($intPart) > 3) {
            $lastThree = substr($intPart, -3);
            $rest = substr($intPart, 0, -3);
            $reversed = strrev($rest);
            $chunks = str_split($reversed, 2);
            $groupedRest = strrev(implode(',', $chunks));
            $formattedInt = $groupedRest . ',' . $lastThree;
        } else {
            $formattedInt = $intPart;
        }

        $symbol = $withSymbol ? '₹' : '';
        return ($isNegative ? '-' : '') . $symbol . $formattedInt . $decimalPart;
    }
}

if (!function_exists('formatINRCompact')) {
    /**
     * Short Indian denomination for compact display (e.g., ₹1.5L, ₹10L, ₹1Cr)
     */
    function formatINRCompact($amount): string {
        $val = (float)($amount ?? 0);
        if ($val >= 10000000) {
            return '₹' . round($val / 10000000, 2) . ' Cr';
        } elseif ($val >= 100000) {
            return '₹' . round($val / 100000, 2) . ' L';
        } elseif ($val >= 1000) {
            return '₹' . round($val / 1000, 1) . ' K';
        }
        return '₹' . number_format($val, 0);
    }
}

if (!function_exists('crtInitials')) {
    /**
     * Extract clean 1-2 character uppercase initials from a person or brand name.
     */
    function crtInitials(string $name): string {
        $clean = trim(preg_replace('/\([^)]*\)/', '', $name));
        if ($clean === '') {
            $clean = trim($name) ?: 'U';
        }
        $parts = preg_split('/\s+/', $clean) ?: [];
        if (count($parts) >= 2) {
            return strtoupper(substr($parts[0], 0, 1) . substr($parts[1], 0, 1));
        }
        return strtoupper(substr($clean, 0, min(2, strlen($clean))));
    }
}

if (!function_exists('crtAvatarSvg')) {
    /**
     * Generate a crisp deterministic SVG initials avatar data URI when no DB image is available.
     */
    function crtAvatarSvg(string $name, int $seed = 0): string {
        $initials = crtInitials($name);
        $palettes = [
            ['#061A38', '#F2B705'],
            ['#0F3D5E', '#E2E8F0'],
            ['#1E3A5F', '#FDE68A'],
            ['#14532D', '#D1FAE5'],
            ['#312E81', '#E0E7FF'],
            ['#4A1D4D', '#F3E8FF'],
        ];
        $idx = abs($seed !== 0 ? $seed : crc32($name)) % count($palettes);
        [$bg, $fg] = $palettes[$idx];
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96" viewBox="0 0 96 96">'
             . '<rect width="96" height="96" rx="48" fill="' . $bg . '"/>'
             . '<text x="50%" y="53%" dominant-baseline="middle" text-anchor="middle" '
             . 'font-family="Inter,Segoe UI,Arial,sans-serif" font-size="34" font-weight="700" fill="' . $fg . '">'
             . htmlspecialchars($initials, ENT_XML1 | ENT_QUOTES, 'UTF-8')
             . '</text></svg>';
        return 'data:image/svg+xml;charset=UTF-8,' . rawurlencode($svg);
    }
}

if (!function_exists('crtAvatarUrl')) {
    /**
     * Return the user/brand avatar URL from the database record, or an initials SVG avatar if missing.
     */
    function crtAvatarUrl(?string $avatarUrl, string $name = 'User', int $seed = 0, string $baseUrl = ''): string {
        $trimmed = trim((string)($avatarUrl ?? ''));
        if ($trimmed !== '') {
            if (
                !str_starts_with($trimmed, 'http://') &&
                !str_starts_with($trimmed, 'https://') &&
                !str_starts_with($trimmed, 'data:') &&
                !str_starts_with($trimmed, '/')
            ) {
                $prefix = rtrim($baseUrl !== '' ? $baseUrl : (defined('BASE_URL') ? BASE_URL : ''), '/');
                return ($prefix !== '' ? $prefix . '/' : '') . ltrim($trimmed, '/');
            }
            return $trimmed;
        }
        return crtAvatarSvg($name, $seed);
    }
}

if (!function_exists('crtIsDemoRecord')) {
    /**
     * Detect whether a campaign or offer belongs to simulated demonstration showcase data.
     */
    function crtIsDemoRecord(array $row): bool {
        $title = (string)($row['title'] ?? $row['campaign_title'] ?? '');
        $brandEmail = (string)($row['brand_email'] ?? '');
        $brandName = (string)($row['brand_name'] ?? '');
        return str_contains($title, '[Demo]')
            || str_contains($brandName, '(Demo)')
            || str_ends_with($brandEmail, '@creatortrust.local');
    }
}

if (!function_exists('crtCampaignThumb')) {
    /**
     * Resolve a distinct, category/brand-relevant local campaign thumbnail URL.
     */
    function crtCampaignThumb(array $row, string $baseUrl = ''): string {
        $prefix = rtrim($baseUrl !== '' ? $baseUrl : (defined('BASE_URL') ? BASE_URL : ''), '/');
        $customBanner = trim((string)($row['banner_url'] ?? ''));
        if ($customBanner !== '') {
            $cleanRel = ltrim($customBanner, '/');
            $absCustom = __DIR__ . '/../' . $cleanRel;
            if (is_file($absCustom)) {
                $ver = @filemtime($absCustom);
                return ($prefix !== '' ? $prefix . '/' : '') . $cleanRel . ($ver ? '?v=' . $ver : '');
            }
        }
        $hay = strtolower(
            (string)($row['brand_name'] ?? '') . ' ' .
            (string)($row['title'] ?? $row['campaign_title'] ?? '') . ' ' .
            (string)($row['category'] ?? '')
        );

        if (str_contains($hay, 'nykaa')) {
            $rel = 'assets/images/prod-nykaa.jpg';
        } elseif (str_contains($hay, 'mamaearth')) {
            $rel = 'assets/images/prod-mamaearth.jpg';
        } elseif (str_contains($hay, 'zara')) {
            $rel = 'assets/images/prod-zara.jpg';
        } elseif (str_contains($hay, 'chanel')) {
            $rel = 'assets/images/prod-chanel.jpg';
        } elseif (str_contains($hay, 'samsung') || str_contains($hay, 'galaxy')) {
            $rel = 'assets/images/prod-samsung.jpg';
        } elseif (str_contains($hay, 'boat') || str_contains($hay, 'airdopes') || str_contains($hay, 'rockerz')) {
            $rel = 'assets/images/prod-boat.jpg';
        } elseif (str_contains($hay, 'puma') || str_contains($hay, 'nitro') || str_contains($hay, 'sneaker')) {
            $rel = 'assets/images/prod-puma.jpg';
        } elseif (str_contains($hay, 'lakm') || str_contains($hay, 'eyeconic')) {
            $rel = 'assets/images/prod-lakme.jpg';
        } elseif (str_contains($hay, 'minimalist') || str_contains($hay, 'niacinamide') || str_contains($hay, 'salicylic')) {
            $rel = 'assets/images/prod-minimalist.jpg';
        } elseif (str_contains($hay, 'coca-cola') || str_contains($hay, 'cocacola') || str_contains($hay, 'coke')) {
            $rel = 'assets/images/prod-cocacola.jpg';
        } elseif (str_contains($hay, 'myntra') || str_contains($hay, 'eors')) {
            $rel = 'assets/images/prod-myntra.jpg';
        } elseif (str_contains($hay, 'kavach')) {
            $techPool = [
                'assets/images/creator-camp-tech.jpg',
                'assets/images/creator-workspace.jpg',
                'assets/images/creator-camp-podcast.jpg',
                'assets/images/section-collab.jpg',
                'assets/images/section-verify.jpg',
                'assets/images/path-brand.jpg',
                'assets/images/hero-collab.jpg',
                'assets/images/section-escrow.jpg',
            ];
            $seedId = (int)($row['campaign_id'] ?? $row['id'] ?? 0);
            $rel = $techPool[abs($seedId) % count($techPool)];
        } elseif (str_contains($hay, 'chai')) {
            $chaiPool = [
                'assets/images/creator-camp-lifestyle.jpg',
                'assets/images/section-collab.jpg',
                'assets/images/hero-collab.jpg',
            ];
            $seedId = (int)($row['campaign_id'] ?? $row['id'] ?? 0);
            $rel = $chaiPool[abs($seedId) % count($chaiPool)];
        } elseif (str_contains($hay, 'techsutra') || str_contains($hay, 'hackathon')) {
            $rel = 'assets/images/creator-camp-podcast.jpg';
        } elseif (str_contains($hay, 'kalakriti')) {
            $rel = 'assets/images/path-brand.jpg';
        } else {
            $pool = [
                'assets/images/creator-camp-tech.jpg',
                'assets/images/creator-camp-lifestyle.jpg',
                'assets/images/creator-camp-podcast.jpg',
                'assets/images/creator-workspace.jpg',
                'assets/images/section-collab.jpg',
                'assets/images/section-verify.jpg',
                'assets/images/path-brand.jpg',
                'assets/images/hero-collab.jpg',
            ];
            $seedId = (int)($row['campaign_id'] ?? $row['id'] ?? 0);
            $rel = $pool[abs($seedId) % count($pool)];
        }

        $absFile = __DIR__ . '/../' . $rel;
        $ver = @filemtime($absFile);
        return ($prefix !== '' ? $prefix . '/' : '') . $rel . ($ver ? '?v=' . $ver : '');
    }
}

if (!function_exists('crtSanitizeOptionalUrl')) {
    /**
     * Validate and normalize optional HTTPS/HTTP profile or portfolio URLs.
     */
    function crtSanitizeOptionalUrl(?string $url): string {
        $u = trim((string)($url ?? ''));
        if ($u === '') return '';
        if (!preg_match('#^https?://#i', $u)) {
            $u = 'https://' . ltrim($u, '/');
        }
        return filter_var($u, FILTER_VALIDATE_URL) ? $u : '';
    }
}

if (!function_exists('crtEncodeApplicationDetails')) {
    /**
     * Encode structured creator application details into campaign_offers.message
     * with plain-text pitch first for backwards compatibility.
     */
    function crtEncodeApplicationDetails(array $details): string {
        $pitch = trim((string)($details['pitch'] ?? ''));
        $meta = [
            'v' => 1,
            'creator_name' => trim((string)($details['creator_name'] ?? '')),
            'creator_email' => trim((string)($details['creator_email'] ?? '')),
            'instagram_url' => crtSanitizeOptionalUrl((string)($details['instagram_url'] ?? '')),
            'youtube_url' => crtSanitizeOptionalUrl((string)($details['youtube_url'] ?? '')),
            'portfolio_url' => crtSanitizeOptionalUrl((string)($details['portfolio_url'] ?? '')),
            'follower_count' => trim((string)($details['follower_count'] ?? '')),
            'engagement_rate' => trim((string)($details['engagement_rate'] ?? '')),
            'experience' => trim((string)($details['experience'] ?? '')),
            'deliverables_confirmed' => !empty($details['deliverables_confirmed']),
            'deliverables_summary' => trim((string)($details['deliverables_summary'] ?? '')),
            'additional_message' => trim((string)($details['additional_message'] ?? '')),
        ];
        $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $pitch . "\n\n---CREATOR_APPLICATION_META---\n" . $json;
    }
}

if (!function_exists('crtParseApplicationDetails')) {
    /**
     * Parse structured creator application details stored in campaign_offers.message.
     */
    function crtParseApplicationDetails(?string $raw): array {
        $text = trim((string)($raw ?? ''));
        $out = [
            'pitch' => $text,
            'creator_name' => '',
            'creator_email' => '',
            'instagram_url' => '',
            'youtube_url' => '',
            'portfolio_url' => '',
            'follower_count' => '',
            'engagement_rate' => '',
            'experience' => '',
            'deliverables_confirmed' => false,
            'deliverables_summary' => '',
            'additional_message' => '',
            'is_structured' => false,
        ];
        if ($text === '') {
            return $out;
        }
        $marker = '---CREATOR_APPLICATION_META---';
        $pos = strpos($text, $marker);
        if ($pos === false) {
            return $out;
        }
        $out['pitch'] = trim(substr($text, 0, $pos));
        $jsonPart = trim(substr($text, $pos + strlen($marker)));
        $decoded = json_decode($jsonPart, true);
        if (is_array($decoded)) {
            $out['is_structured'] = true;
            foreach ([
                'creator_name', 'creator_email', 'instagram_url', 'youtube_url',
                'portfolio_url', 'follower_count', 'engagement_rate',
                'experience', 'deliverables_summary', 'additional_message'
            ] as $k) {
                if (isset($decoded[$k])) {
                    $out[$k] = trim((string)$decoded[$k]);
                }
            }
            $out['deliverables_confirmed'] = !empty($decoded['deliverables_confirmed']);
        }
        return $out;
    }
}

if (!function_exists('crtDisplayTitle')) {
    /**
     * Clean visible campaign title for UI presentation (strips [Demo] / (Demo) tags without changing DB).
     */
    function crtDisplayTitle(?string $title): string {
        $s = trim((string)($title ?? ''));
        if ($s === '') return 'Campaign';
        $s = preg_replace('/\s*[\[\(]\s*demo\s*[\]\)]\s*/i', ' ', $s);
        $s = preg_replace('/\s{2,}/', ' ', (string)$s);
        return trim((string)$s, " \t\n\r\0\x0B-\xE2\x80\x94");
    }
}

if (!function_exists('crtDisplayBrandName')) {
    /**
     * Clean visible brand name for UI presentation (e.g., "Nykaa (Demo)" -> "Nykaa").
     */
    function crtDisplayBrandName(?string $name): string {
        $s = trim((string)($name ?? ''));
        if ($s === '') return 'Brand Partner';
        $s = preg_replace('/\s*[\[\(]\s*demo\s*[\]\)]\s*/i', ' ', $s);
        $s = preg_replace('/\bdemo\b$/i', '', (string)$s);
        $s = preg_replace('/\s{2,}/', ' ', (string)$s);
        return trim((string)$s);
    }
}

if (!function_exists('crtDisplayCopy')) {
    /**
     * Normalize descriptions and ledger notes for clean UI presentation without mutating database text.
     */
    function crtDisplayCopy(?string $text, string $fallback = ''): string {
        $s = crtDisplayTitle($text);
        if ($s === '' || $s === 'Campaign') {
            return $fallback !== '' ? $fallback : 'Milestone-protected brand collaboration on CreatorTrust.';
        }
        if (preg_match('/simulated\s+demo(nstration)?\s+(sponsorship\s+showcase|invitation\s+for\s+creatortrust)/i', $s)) {
            return $fallback !== '' ? $fallback : 'Milestone-protected brand collaboration on CreatorTrust with verified deliverable tracking.';
        }
        if (preg_match('/simulated\s+demo\s+invitation\s+escrow/i', $s)) {
            return 'Direct invitation milestone escrow settlement.';
        }
        if (preg_match('/simulated\s+demo\s+escrow\s+entry/i', $s)) {
            return 'CreatorTrust milestone escrow ledger entry.';
        }
        return $s;
    }
}

if (!function_exists('brandCreatorShowcaseThumb')) {
    /**
     * Resolve a creator-focused content preview image for Brand My Campaigns cards.
     * Priority: real YouTube deliverable thumbnail -> uploaded campaign banner -> realistic creator-work photo.
     */
    function brandCreatorShowcaseThumb(array $row, string $baseUrl = ''): array {
        $prefix = rtrim($baseUrl !== '' ? $baseUrl : (defined('BASE_URL') ? BASE_URL : ''), '/');
        $contentUrl = trim((string)($row['content_url'] ?? ''));
        if ($contentUrl !== '' && preg_match('/(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{6,15})/', $contentUrl, $m)) {
            $ytId = $m[1];
            // Avoid generic placeholder video ID dQw4w9WgXcQ as showcase thumbnail
            if (strcasecmp($ytId, 'dQw4w9WgXcQ') !== 0) {
                return [
                    'url' => 'https://img.youtube.com/vi/' . $ytId . '/hqdefault.jpg',
                    'youtube_id' => $ytId,
                    'source' => 'youtube_deliverable',
                ];
            }
        }

        $customBanner = trim((string)($row['banner_url'] ?? ''));
        if ($customBanner !== '') {
            $cleanRel = ltrim($customBanner, '/');
            $absCustom = __DIR__ . '/../' . $cleanRel;
            if (is_file($absCustom)) {
                $ver = @filemtime($absCustom);
                return [
                    'url' => ($prefix !== '' ? $prefix . '/' : '') . $cleanRel . ($ver ? '?v=' . $ver : ''),
                    'youtube_id' => null,
                    'source' => 'uploaded_banner',
                ];
            }
        }

        $hay = strtolower(
            (string)($row['category'] ?? '') . ' ' .
            (string)($row['title'] ?? '') . ' ' .
            (string)($row['product_name'] ?? '') . ' ' .
            (string)($row['deliverable_type'] ?? '')
        );

        if (str_contains($hay, 'audio') || str_contains($hay, 'kavach') || str_contains($hay, 'mic') || str_contains($hay, 'earbud') || str_contains($hay, 'headphone') || str_contains($hay, 'boat') || str_contains($hay, 'podcast')) {
            $rel = 'assets/images/creator-work-audio.jpg';
        } elseif (str_contains($hay, 'fashion') || str_contains($hay, 'kurta') || str_contains($hay, 'khadi') || str_contains($hay, 'apparel') || str_contains($hay, 'myntra') || str_contains($hay, 'zara') || str_contains($hay, 'puma') || str_contains($hay, 'kalakriti')) {
            $rel = 'assets/images/creator-work-fashion.jpg';
        } elseif (str_contains($hay, 'beauty') || str_contains($hay, 'skincare') || str_contains($hay, 'makeup') || str_contains($hay, 'nykaa') || str_contains($hay, 'mamaearth') || str_contains($hay, 'lakm') || str_contains($hay, 'minimalist') || str_contains($hay, 'chanel')) {
            $rel = 'assets/images/creator-work-beauty.jpg';
        } elseif (str_contains($hay, 'food') || str_contains($hay, 'beverage') || str_contains($hay, 'drink') || str_contains($hay, 'tea') || str_contains($hay, 'chai') || str_contains($hay, 'coca') || str_contains($hay, 'snack')) {
            $rel = 'assets/images/creator-work-food.jpg';
        } else {
            $rel = 'assets/images/creator-work-tech.jpg';
        }

        $ver = @filemtime(__DIR__ . '/../' . $rel);
        return [
            'url' => ($prefix !== '' ? $prefix . '/' : '') . $rel . ($ver ? '?v=' . $ver : ''),
            'youtube_id' => null,
            'source' => 'creator_showcase',
        ];
    }
}


