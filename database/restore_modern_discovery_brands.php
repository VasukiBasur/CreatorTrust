<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Restore Modern Showcase Brands in Discover Campaigns
 * Ensures Nykaa, Mamaearth, Coca-Cola, Myntra, and boAt exist cleanly with
 * authentic local SVG logos and open APPROVED discovery campaigns (realistic ₹15k–₹22k)
 * without inflating creator earnings, collaborations, or notifications.
 */
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "MySQL connection unavailable.\n");
    exit(1);
}

$pdo = Database::getConnection();
$ownsTx = !$pdo->inTransaction();
if ($ownsTx) {
    $pdo->beginTransaction();
}

try {
    $demoHash = password_hash('password123', PASSWORD_BCRYPT);

    $brands = [
        [
            'id' => 18,
            'name' => 'Nykaa',
            'email' => 'nykaa.demo@creatortrust.local',
            'platform' => 'instagram',
            'handle' => '@nykaa',
            'avatar' => 'assets/images/brand-nykaa.svg',
            'bio' => 'Omnichannel beauty & skincare showcase brand (Simulated Demo Partner on CreatorTrust).',
            'campaign' => [
                'title' => 'Nykaa Glow & Hydrate Serum Reel Showcase [Demo]',
                'category' => 'Beauty & Skincare',
                'platform' => 'instagram',
                'budget' => 18000.00,
                'deliverable_type' => 'Instagram Reel (45–60s)',
                'description' => 'Create an authentic morning glow skincare routine featuring Nykaa SkinRx Vitamin C + Hyaluronic Serum.',
                'requirements' => '1 Instagram Reel in natural lighting, clear texture swatch, #NykaaSkinRx mention, 24h post retention check.',
                'days_offset' => 22,
                'created_days_ago' => 1,
            ],
        ],
        [
            'id' => 19,
            'name' => 'Mamaearth',
            'email' => 'mamaearth.demo@creatortrust.local',
            'platform' => 'youtube',
            'handle' => '@mamaearth.in',
            'avatar' => 'assets/images/brand-mamaearth.svg',
            'bio' => 'Toxin-free natural skincare & haircare showcase brand (Simulated Demo Partner on CreatorTrust).',
            'campaign' => [
                'title' => 'Mamaearth Onion Scalp Care Routine Feature [Demo]',
                'category' => 'Skincare & Personal Care',
                'platform' => 'youtube',
                'budget' => 15000.00,
                'deliverable_type' => 'YouTube Shorts / Integration',
                'description' => 'Share a practical 45-second haircare transformation tip highlighting natural onion extract ingredients.',
                'requirements' => '1 YouTube Short with product close-up, pinned link in description, minimum 24h verified retention.',
                'days_offset' => 19,
                'created_days_ago' => 2,
            ],
        ],
        [
            'id' => 27,
            'name' => 'Coca-Cola',
            'email' => 'cocacola.demo@creatortrust.local',
            'platform' => 'youtube',
            'handle' => '@cocacola_india',
            'avatar' => 'assets/images/brand-cocacola.svg',
            'bio' => 'Global refreshment & youth lifestyle showcase brand (Simulated Demo Partner on CreatorTrust).',
            'campaign' => [
                'title' => 'Coca-Cola Zero Sugar Chill Summer Integration [Demo]',
                'category' => 'Beverages & Lifestyle',
                'platform' => 'youtube',
                'budget' => 22000.00,
                'deliverable_type' => 'Lifestyle Integration Short',
                'description' => 'Capture chilled weekend hangout vibes or creator studio break with Coca-Cola Zero Sugar.',
                'requirements' => '1 integrated YouTube video or Short featuring crisp chilled pour shot and creator music vibe.',
                'days_offset' => 25,
                'created_days_ago' => 2,
            ],
        ],
        [
            'id' => 28,
            'name' => 'Myntra',
            'email' => 'myntra.demo@creatortrust.local',
            'platform' => 'instagram',
            'handle' => '@myntra',
            'avatar' => 'assets/images/brand-myntra.svg',
            'bio' => 'Fashion, lifestyle & creator trendsetter marketplace (Simulated Demo Partner on CreatorTrust).',
            'campaign' => [
                'title' => 'Myntra Studio Festive Capsule Styling Edit [Demo]',
                'category' => 'Fashion & Apparel',
                'platform' => 'instagram',
                'budget' => 20000.00,
                'deliverable_type' => 'Lookbook Carousel + Reel',
                'description' => 'Curate 3 effortless festive & casual streetwear outfit transitions sourced via Myntra Studio.',
                'requirements' => '1 fast-cut outfit transition Reel with fit notes in caption and verified 24h live check.',
                'days_offset' => 24,
                'created_days_ago' => 3,
            ],
        ],
        [
            'id' => 23,
            'name' => 'boAt',
            'email' => 'boat.demo@creatortrust.local',
            'platform' => 'instagram',
            'handle' => '@boat.nirvana',
            'avatar' => 'assets/images/brand-boat.svg',
            'bio' => 'Consumer audio & wearables lifestyle showcase brand (Simulated Demo Partner on CreatorTrust).',
            'campaign' => [
                'title' => 'boAt Nirvana ANC Studio Earbuds Launch [Demo]',
                'category' => 'Audio & Wearables',
                'platform' => 'instagram',
                'budget' => 16000.00,
                'deliverable_type' => 'Instagram Unboxing & Mic Test Reel',
                'description' => 'Demonstrate outdoor noise cancellation and studio editing clarity with boAt Nirvana ANC earbuds.',
                'requirements' => '1 Instagram Reel testing ANC outdoors + indoor voiceover, minimum 24h verified link retention.',
                'days_offset' => 20,
                'created_days_ago' => 1,
            ],
        ],
    ];

    $restoredCount = 0;
    foreach ($brands as $b) {
        $existingBrand = Database::fetch(
            "SELECT id FROM users WHERE email = ? OR id = ? LIMIT 1",
            [$b['email'], $b['id']]
        );
        if ($existingBrand) {
            $brandId = (int)$existingBrand['id'];
            Database::execute(
                "UPDATE users SET name = ?, email = ?, role = 'brand', platform = ?, handle = ?, avatar_url = ?, bio = ?, status = 'active' WHERE id = ?",
                [$b['name'], $b['email'], $b['platform'], $b['handle'], $b['avatar'], $b['bio'], $brandId]
            );
        } else {
            Database::execute(
                "INSERT INTO users (name, email, password_hash, role, platform, handle, bio, avatar_url, simulated_balance, status)
                 VALUES (?, ?, ?, 'brand', ?, ?, ?, ?, 75000.00, 'active')",
                [$b['name'], $b['email'], $demoHash, $b['platform'], $b['handle'], $b['bio'], $b['avatar']]
            );
            $brandId = (int)Database::lastInsertId();
        }

        $c = $b['campaign'];
        $existingCamp = Database::fetch(
            "SELECT id FROM campaigns WHERE brand_id = ? AND status = 'APPROVED' AND (selected_creator_id IS NULL OR selected_creator_id = 0) LIMIT 1",
            [$brandId]
        );
        if (!$existingCamp) {
            Database::execute(
                "INSERT INTO campaigns (brand_id, title, description, requirements, guidelines, budget, platform, category, follower_range, deliverable_type, retention_hours, retention_days, deadline, status, selected_creator_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, '10K-100K', ?, 24, 1, DATE_ADD(CURDATE(), INTERVAL ? DAY), 'APPROVED', NULL, DATE_SUB(NOW(), INTERVAL ? DAY))",
                [
                    $brandId,
                    $c['title'],
                    $c['description'],
                    $c['requirements'],
                    $c['requirements'],
                    $c['budget'],
                    $c['platform'],
                    $c['category'],
                    $c['deliverable_type'],
                    $c['days_offset'],
                    $c['created_days_ago'],
                ]
            );
            $restoredCount++;
        } else {
            Database::execute(
                "UPDATE campaigns SET title = ?, description = ?, requirements = ?, guidelines = ?, budget = ?, platform = ?, category = ?, deliverable_type = ?, status = 'APPROVED', selected_creator_id = NULL WHERE id = ?",
                [
                    $c['title'],
                    $c['description'],
                    $c['requirements'],
                    $c['requirements'],
                    $c['budget'],
                    $c['platform'],
                    $c['category'],
                    $c['deliverable_type'],
                    (int)$existingCamp['id'],
                ]
            );
        }
    }

    if ($ownsTx) {
        $pdo->commit();
    }
    if (PHP_SAPI === 'cli' && basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
        echo json_encode([
            'modern_brands_restored' => count($brands),
            'new_campaigns_inserted' => $restoredCount,
            'total_open_discover' => (int)(Database::fetch("SELECT COUNT(*) AS c FROM campaigns WHERE status='APPROVED' AND (selected_creator_id IS NULL OR selected_creator_id = 0)")['c'] ?? 0),
        ], JSON_PRETTY_PRINT) . "\n";
    }
} catch (Throwable $e) {
    if ($ownsTx && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Restore failed: " . $e->getMessage() . "\n");
    exit(1);
}
