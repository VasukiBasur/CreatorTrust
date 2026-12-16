<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * Safe one-time reconciliation of leftover E2E test rows + idempotent seeding of
 * clearly labeled Simulated Demo Brands & Campaigns (Nykaa, Mamaearth, Zara, Chanel).
 */
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "MySQL not connected.\n");
    exit(1);
}

$pdo = Database::getConnection();
$pdo->beginTransaction();

try {
    // 1. Reconcile confirmed leftover automated test campaigns cleanly (preserving genuine records)
    $dupCamps = Database::query(
        "SELECT id FROM campaigns
         WHERE title LIKE 'E2E %'
            OR title LIKE 'Dispute Test %'
            OR title LIKE 'Test Refund %'
            OR title LIKE 'TEMP_CRT_%'"
    );
    $dupIds = array_map(fn($r) => (int)$r['id'], $dupCamps);
    if (!empty($dupIds)) {
        $ph = implode(',', array_fill(0, count($dupIds), '?'));
        Database::execute("DELETE FROM verification_logs WHERE campaign_id IN ({$ph})", $dupIds);
        Database::execute("DELETE FROM disputes WHERE campaign_id IN ({$ph})", $dupIds);
        Database::execute("DELETE FROM settlements WHERE campaign_id IN ({$ph})", $dupIds);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id IN ({$ph})", $dupIds);
        Database::execute("DELETE FROM deliverables WHERE campaign_id IN ({$ph})", $dupIds);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id IN ({$ph})", $dupIds);
        foreach ($dupIds as $did) {
            Database::execute("DELETE FROM notifications WHERE link = ?", ["campaigns/view.php?id={$did}"]);
        }
        Database::execute("DELETE FROM campaigns WHERE id IN ({$ph})", $dupIds);
    }

    // 2. Ensure 4 recognizable Demo Brands exist (clearly labeled Demo in name/email/bio)
    $demoPwHash = password_hash('DemoPass#2026!', PASSWORD_BCRYPT);
    $demoBrands = [
        [
            'name' => 'Nykaa',
            'email' => 'nykaa.demo@creatortrust.local',
            'handle' => '@nykaa_demo',
            'platform' => 'instagram',
            'bio' => 'Simulated Demo Brand — Beauty and Makeup (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-nykaa.svg',
        ],
        [
            'name' => 'Mamaearth',
            'email' => 'mamaearth.demo@creatortrust.local',
            'handle' => '@mamaearth_demo',
            'platform' => 'youtube',
            'bio' => 'Simulated Demo Brand — Skincare and Personal Care (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-mamaearth.svg',
        ],
        [
            'name' => 'Zara',
            'email' => 'zara.demo@creatortrust.local',
            'handle' => '@zara_demo',
            'platform' => 'instagram',
            'bio' => 'Simulated Demo Brand — Fashion and Lifestyle (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-zara.svg',
        ],
        [
            'name' => 'Chanel',
            'email' => 'chanel.demo@creatortrust.local',
            'handle' => '@chanel_demo',
            'platform' => 'youtube',
            'bio' => 'Simulated Demo Brand — Luxury Beauty and Fashion (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-chanel.svg',
        ],
        [
            'name' => 'Samsung',
            'email' => 'samsung.demo@creatortrust.local',
            'handle' => '@samsung_demo',
            'platform' => 'youtube',
            'bio' => 'Simulated Demo Brand — Smartphones & Consumer Electronics (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-samsung.svg',
        ],
        [
            'name' => 'boAt',
            'email' => 'boat.demo@creatortrust.local',
            'handle' => '@boat_demo',
            'platform' => 'instagram',
            'bio' => 'Simulated Demo Brand — Audio & Lifestyle Wearables (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-boat.svg',
        ],
        [
            'name' => 'Puma',
            'email' => 'puma.demo@creatortrust.local',
            'handle' => '@puma_demo',
            'platform' => 'instagram',
            'bio' => 'Simulated Demo Brand — Athletic Footwear & Sportswear (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-puma.svg',
        ],
        [
            'name' => 'Lakmé',
            'email' => 'lakme.demo@creatortrust.local',
            'handle' => '@lakme_demo',
            'platform' => 'instagram',
            'bio' => 'Simulated Demo Brand — Cosmetics & Color Beauty (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-lakme.svg',
        ],
        [
            'name' => 'Minimalist',
            'email' => 'minimalist.demo@creatortrust.local',
            'handle' => '@minimalist_demo',
            'platform' => 'youtube',
            'bio' => 'Simulated Demo Brand — Clinical Skincare Actives (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-minimalist.svg',
        ],
        [
            'name' => 'Coca-Cola',
            'email' => 'cocacola.demo@creatortrust.local',
            'handle' => '@cocacola_demo',
            'platform' => 'youtube',
            'bio' => 'Simulated Demo Brand — Beverages & Lifestyle Campaigns (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-cocacola.svg',
        ],
        [
            'name' => 'Myntra',
            'email' => 'myntra.demo@creatortrust.local',
            'handle' => '@myntra_demo',
            'platform' => 'instagram',
            'bio' => 'Simulated Demo Brand — Online Fashion & Styling (Not an actual commercial sponsorship partnership).',
            'avatar_url' => 'assets/images/brand-myntra.svg',
        ],
    ];

    $brandIds = [];
    foreach ($demoBrands as $db) {
        $existing = Database::fetch("SELECT id FROM users WHERE email = ?", [$db['email']]);
        if ($existing) {
            $bid = (int)$existing['id'];
            Database::execute(
                "UPDATE users SET name = ?, handle = ?, platform = ?, bio = ?, avatar_url = ?, status = 'active' WHERE id = ?",
                [$db['name'], $db['handle'], $db['platform'], $db['bio'], $db['avatar_url'], $bid]
            );
        } else {
            Database::execute(
                "INSERT INTO users (name, email, password_hash, role, handle, platform, bio, avatar_url, simulated_balance, status)
                 VALUES (?, ?, ?, 'brand', ?, ?, ?, ?, 1500000.00, 'active')",
                [$db['name'], $db['email'], $demoPwHash, $db['handle'], $db['platform'], $db['bio'], $db['avatar_url']]
            );
            $bid = (int)Database::lastInsertId();
        }
        $brandIds[$db['email']] = $bid;
    }

    // 3. Seed clearly tagged Demo Campaigns + Applications (17) + Invitations (17 total incl existing) + 4 Open Discover
    // Check if already seeded
    $alreadySeeded = (int)(Database::fetch("SELECT COUNT(*) c FROM campaigns WHERE title LIKE '%[Demo]'")['c'] ?? 0);
    if ($alreadySeeded === 0) {
        $nykaaId = $brandIds['nykaa.demo@creatortrust.local'];
        $mamaId  = $brandIds['mamaearth.demo@creatortrust.local'];
        $zaraId  = $brandIds['zara.demo@creatortrust.local'];
        $chanelId = $brandIds['chanel.demo@creatortrust.local'];

        // Open APPROVED campaigns for Discover Campaigns + Recent Campaigns
        $openDemos = [
            [$nykaaId, 'Nykaa Matte Luxe Lip Tint Launch [Demo]', 'Beauty and Makeup', 'instagram', 38000, 'Instagram Reel', 2],
            [$mamaId, 'Mamaearth Vitamin C Daily Glow Serum [Demo]', 'Skincare and Personal Care', 'youtube', 32000, 'YouTube Integration', 3],
            [$zaraId, 'Zara Autumn Tailored Linen Edit [Demo]', 'Fashion and Lifestyle', 'instagram', 46000, 'Instagram Carousel + Reel', 4],
            [$chanelId, 'Chanel Les Beiges Luminous Vanity Edit [Demo]', 'Luxury Beauty and Fashion', 'youtube', 82000, 'Dedicated Editorial Video', 5],
        ];
        foreach ($openDemos as [$bid, $title, $cat, $plat, $budget, $delivType, $daysAgo]) {
            Database::execute(
                "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, follower_range, deliverable_type, retention_hours, deadline, status, selected_creator_id, created_at)
                 VALUES (?, ?, 'Simulated demonstration sponsorship showcase for CreatorTrust academic prototype.', '1 published post retained for 24h verification.', ?, ?, ?, '10K-100K', ?, 24, DATE_ADD(CURDATE(), INTERVAL 18 DAY), 'APPROVED', NULL, DATE_SUB(NOW(), INTERVAL ? DAY))",
                [$bid, $title, $budget, $plat, $cat, $delivType, $daysAgo]
            );
        }

        // 17 Creator #4 Applications (spans 15+ to exercise pagination cleanly, distinct campaigns & categories)
        $appsSpec = [
            [$nykaaId, 'Nykaa Hydra-Matte Foundation Shade Guide [Demo]', 'Beauty and Makeup', 'instagram', 36000, 'PENDING', 'APPROVED', 1, 'Sharing swatch reel across medium-warm tones with honest daylight closeups.'],
            [$mamaId, 'Mamaearth Rice Water Glossy Hair Ritual [Demo]', 'Skincare and Personal Care', 'youtube', 29000, 'ACCEPTED', 'SETTLED', 3, '7-day wash cycle results integrated in my Sunday creator routine vlog.'],
            [$zaraId, 'Zara Monochrome Capsule Wardrobe Try-On [Demo]', 'Fashion and Lifestyle', 'instagram', 44000, 'PENDING', 'APPROVED', 5, 'Three smart-casual workwear silhouettes styled in crisp studio lighting.'],
            [$chanelId, 'Chanel Rouge Allure Velvet Collector Showcase [Demo]', 'Luxury Beauty and Fashion', 'youtube', 78000, 'REJECTED', 'APPROVED', 7, 'High-craft macro cinematography spotlighting shade longevity.'],
            [$nykaaId, 'Nykaa Superlight Gel Sunscreen Summer Test [Demo]', 'Beauty and Makeup', 'youtube', 34000, 'ACCEPTED', 'FUNDS_HELD', 10, 'UV camera wear-test comparison over 8 outdoor hours.'],
            [$mamaId, 'Mamaearth Ubtan Gentle Face Wash Series [Demo]', 'Skincare and Personal Care', 'instagram', 24000, 'PENDING', 'APPROVED', 14, 'Before/after morning cleanser transition Reel with honest texture breakdown.'],
            [$zaraId, 'Zara Studio Evening Knitwear Lookbook [Demo]', 'Fashion and Lifestyle', 'instagram', 41000, 'REJECTED', 'APPROVED', 19, 'Minimal loft transitions featuring tonal neutral knit sets.'],
            [$chanelId, 'Chanel Chance Eau Tendre Dressing Table Film [Demo]', 'Luxury Beauty and Fashion', 'youtube', 92000, 'PENDING', 'APPROVED', 24, 'Cinematic storytelling short with subtle ambient sound design.'],
            [2, 'Kavach Studio Boom Arm Creator Setup [Demo]', 'Tech & Gadgets', 'youtube', 39000, 'ACCEPTED', 'SETTLED', 29, 'Desk ergonomics and zero-vibration microphone isolation breakdown.'],
            [3, 'ChaiPoint Masala Reserve Morning Ritual [Demo]', 'Food & Beverage', 'instagram', 21000, 'ACCEPTED', 'SETTLED', 35, 'Cozy studio brew B-roll while editing long-form scripts.'],
            [$nykaaId, 'Nykaa Wanderlust Body Mist Travel Pack [Demo]', 'Beauty and Makeup', 'instagram', 26500, 'ACCEPTED', 'SETTLED', 42, 'Packing three signature scents for a 48-hour creator summit trip.'],
            [$mamaId, 'Mamaearth Rosemary Scalp Serum 14-Day Log [Demo]', 'Skincare and Personal Care', 'youtube', 31000, 'REJECTED', 'APPROVED', 51, 'Bi-weekly application diary with close-up hairline tracking.'],
            [$zaraId, 'Zara Minimalist Travel Weekender Styling [Demo]', 'Fashion and Lifestyle', 'youtube', 48000, 'ACCEPTED', 'SETTLED', 63, 'Packing 5 versatile pieces for tech conference travel.'],
            [8, 'KalaKriti Handloom Indigo Kurta Edit [Demo]', 'Fashion and Lifestyle', 'instagram', 27500, 'ACCEPTED', 'SETTLED', 76, 'Highlighting artisan weave details in heritage courtyard lighting.'],
            [7, 'TechSutra Cloud DevToolkit Walkthrough [Demo]', 'Tech & Gadgets', 'youtube', 52000, 'PENDING', 'APPROVED', 88, 'Live developer deployment workflow tutorial with benchmark timings.'],
            [$chanelId, 'Chanel Camellia Hydration Mist Review [Demo]', 'Luxury Beauty and Fashion', 'instagram', 68000, 'ACCEPTED', 'SETTLED', 104, 'Skincare prep reel prior to red-carpet creator awards night.'],
            [$nykaaId, 'Nykaa Skin Genius Barrier Repair Balm [Demo]', 'Beauty and Makeup', 'youtube', 33000, 'REJECTED', 'APPROVED', 120, 'Overnight winter hydration test with dermatologist notes.'],
        ];

        foreach ($appsSpec as [$bid, $title, $cat, $plat, $budget, $appStatus, $campStatus, $daysAgo, $pitch]) {
            $selCreator = ($appStatus === 'ACCEPTED') ? 4 : null;
            Database::execute(
                "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, follower_range, deliverable_type, retention_hours, deadline, status, selected_creator_id, created_at, updated_at)
                 VALUES (?, ?, 'Simulated demonstration sponsorship showcase for CreatorTrust prototype.', 'Publish agreed deliverable and maintain 24h live visibility.', ?, ?, ?, '10K-100K', 'Creator Integration', 24, DATE_ADD(CURDATE(), INTERVAL 15 DAY), ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY), DATE_SUB(NOW(), INTERVAL ? DAY))",
                [$bid, $title, $budget, $plat, $cat, $campStatus, $selCreator, $daysAgo, $daysAgo]
            );
            $cid = (int)Database::lastInsertId();
            Database::execute(
                "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, created_at, responded_at)
                 VALUES (?, 4, 'APPLICATION', ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY), ?)",
                [$cid, $budget, $pitch, $appStatus, $daysAgo, $appStatus === 'PENDING' ? null : date('Y-m-d H:i:s', strtotime("-{$daysAgo} days"))]
            );
            if ($appStatus === 'ACCEPTED') {
                $etStatus = ($campStatus === 'SETTLED') ? 'RELEASED' : 'HELD';
                $txType = ($campStatus === 'SETTLED') ? 'RELEASE_SIMULATED' : 'DEPOSIT_SIMULATED';
                Database::execute(
                    "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, status, reference_code, notes, created_at)
                     VALUES (?, ?, 4, ?, ?, ?, ?, 'Simulated demo escrow entry', DATE_SUB(NOW(), INTERVAL ? DAY))",
                    [$cid, $bid, $txType, $budget, $etStatus, 'ESC-DEMO-' . $cid, $daysAgo]
                );
            }
        }

        // 13 New Brand Invitations (plus 4 genuine Kavach = 17 total invitations so pagination shows 15 + 2!)
        $invSpec = [
            [$nykaaId, 'Nykaa Festive Glow Box Creator Invite [Demo]', 'Beauty and Makeup', 'instagram', 42000, 'PENDING', 'OFFERED', 1, 'Exclusive creator invite: Showcase our Festive Glow collector kit in an unboxing Reel.'],
            [$mamaId, 'Mamaearth Beetroot Natural Tint Campaign [Demo]', 'Skincare and Personal Care', 'instagram', 31000, 'PENDING', 'OFFERED', 2, 'We loved your Skincare tutorials—inviting you to highlight our beetroot lip & cheek tint.'],
            [$zaraId, 'Zara SRPLS Utility Capsule Feature [Demo]', 'Fashion and Lifestyle', 'youtube', 54000, 'PENDING', 'OFFERED', 4, 'Direct invitation for a 3-piece styling lookbook in your signature clean aesthetic.'],
            [$chanelId, 'Chanel Sublimage Velvet Cream Spotlight [Demo]', 'Luxury Beauty and Fashion', 'youtube', 95000, 'PENDING', 'OFFERED', 6, 'Curated luxury skincare invitation featuring packaging details and texture application.'],
            [$nykaaId, 'Nykaa Clay It Cool Detox Mask Integration [Demo]', 'Beauty and Makeup', 'youtube', 35000, 'ACCEPTED', 'FUNDS_HELD', 9, 'Invited for Sunday Self-Care Vlog segment; simulated escrow funded.'],
            [$mamaId, 'Mamaearth Aqua Glow Gel Moisturizer [Demo]', 'Skincare and Personal Care', 'instagram', 27000, 'ACCEPTED', 'SETTLED', 16, 'Hydration series invitation completed and settled.'],
            [$zaraId, 'Zara Atelier Fragrance Discovery Invite [Demo]', 'Fashion and Lifestyle', 'instagram', 38500, 'DECLINED', 'APPROVED', 21, 'Seasonal fragrance launch storytelling invitation.'],
            [$chanelId, 'Chanel Coco Mademoiselle Evening Reel [Demo]', 'Luxury Beauty and Fashion', 'instagram', 88000, 'ACCEPTED', 'SETTLED', 32, 'Evening wear & signature fragrance showcase invitation.'],
            [$nykaaId, 'Nykaa Nail Enamel Pastels Spring Edit [Demo]', 'Beauty and Makeup', 'instagram', 23500, 'ACCEPTED', 'SETTLED', 48, 'Spring manicure palette creator showcase.'],
            [$mamaId, 'Mamaearth Multani Mitti Heritage Pack [Demo]', 'Skincare and Personal Care', 'youtube', 29500, 'DECLINED', 'APPROVED', 60, 'Traditional clay care modern creator integration.'],
            [$zaraId, 'Zara Resort Wear Linen Shorts Feature [Demo]', 'Fashion and Lifestyle', 'instagram', 43000, 'ACCEPTED', 'SETTLED', 74, 'Summer resort capsule reel series.'],
            [$chanelId, 'Chanel N°1 Red Camellia Serum Invite [Demo]', 'Luxury Beauty and Fashion', 'youtube', 90000, 'ACCEPTED', 'SETTLED', 95, 'Flagship botanical luxury skincare feature.'],
            [3, 'ChaiPoint Cold Brew Bottle Creator Invite [Demo]', 'Food & Beverage', 'instagram', 22000, 'ACCEPTED', 'SETTLED', 110, 'Studio desk hydration shoutout invitation.'],
        ];

        foreach ($invSpec as [$bid, $title, $cat, $plat, $budget, $invStatus, $campStatus, $daysAgo, $msg]) {
            $selCreator = ($invStatus === 'DECLINED') ? null : 4;
            Database::execute(
                "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, follower_range, deliverable_type, retention_hours, deadline, status, selected_creator_id, created_at, updated_at)
                 VALUES (?, ?, 'Simulated demonstration invitation for CreatorTrust showcase.', 'Complete sponsored asset delivery within campaign timeline.', ?, ?, ?, '10K-100K', 'Sponsored Deliverable', 24, DATE_ADD(CURDATE(), INTERVAL 14 DAY), ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY), DATE_SUB(NOW(), INTERVAL ? DAY))",
                [$bid, $title, $budget, $plat, $cat, $campStatus, $selCreator, $daysAgo, $daysAgo]
            );
            $cid = (int)Database::lastInsertId();
            Database::execute(
                "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, created_at, responded_at)
                 VALUES (?, 4, 'INVITATION', ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY), ?)",
                [$cid, $budget, $msg, $invStatus, $daysAgo, $invStatus === 'PENDING' ? null : date('Y-m-d H:i:s', strtotime("-{$daysAgo} days"))]
            );
            if ($campStatus === 'FUNDS_HELD' || $campStatus === 'SETTLED') {
                $etStatus = ($campStatus === 'SETTLED') ? 'RELEASED' : 'HELD';
                $txType = ($campStatus === 'SETTLED') ? 'RELEASE_SIMULATED' : 'DEPOSIT_SIMULATED';
                Database::execute(
                    "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, status, reference_code, notes, created_at)
                     VALUES (?, ?, 4, ?, ?, ?, ?, 'Simulated demo invitation escrow', DATE_SUB(NOW(), INTERVAL ? DAY))",
                    [$cid, $bid, $txType, $budget, $etStatus, 'ESC-INV-' . $cid, $daysAgo]
                );
            }
        }
    }

    // 4. Idempotently ensure the 7 additional diverse Demo Brands (Samsung, boAt, Puma, Lakmé, Minimalist, Coca-Cola, Myntra) have distinct campaigns
    $hasExtendedBrands = (int)(Database::fetch("SELECT COUNT(*) c FROM campaigns WHERE title LIKE '%Samsung%'")['c'] ?? 0);
    if ($hasExtendedBrands === 0) {
        $samId = $brandIds['samsung.demo@creatortrust.local'];
        $boatId = $brandIds['boat.demo@creatortrust.local'];
        $pumaId = $brandIds['puma.demo@creatortrust.local'];
        $lakmeId = $brandIds['lakme.demo@creatortrust.local'];
        $minId = $brandIds['minimalist.demo@creatortrust.local'];
        $cokeId = $brandIds['cocacola.demo@creatortrust.local'];
        $mynId = $brandIds['myntra.demo@creatortrust.local'];

        // Open Discover Campaigns for each new demo brand (zero duplicate brands in Recent Campaigns)
        $extOpen = [
            [$samId, 'Samsung Galaxy S24 Camera Low-Light Challenge [Demo]', 'Tech & Gadgets', 'youtube', 72000, 'Dedicated Tech Review', 1],
            [$boatId, 'boAt Nirvana ANC Studio Earbuds Drop [Demo]', 'Audio & Wearables', 'instagram', 28000, 'Instagram Reel', 1],
            [$pumaId, 'Puma Velocity Nitro 3 Marathon Prep [Demo]', 'Sportswear & Fitness', 'instagram', 45000, 'Running Transition Reel', 2],
            [$lakmeId, 'Lakmé 9to5 Matte Lip Showcase [Demo]', 'Beauty and Makeup', 'instagram', 34000, 'Shade Swatch Reel', 2],
            [$minId, 'Minimalist Niacinamide 10% Routine [Demo]', 'Skincare and Personal Care', 'youtube', 31000, 'Clinical Ingredient Breakdown', 3],
            [$cokeId, 'Coca-Cola Zero Sugar Chill Summer Film [Demo]', 'Beverages & Lifestyle', 'youtube', 58000, 'Lifestyle Integration Short', 3],
            [$mynId, 'Myntra End of Reason Style Edit [Demo]', 'Fashion and Lifestyle', 'instagram', 49000, 'Lookbook Carousel + Reel', 4],
        ];
        foreach ($extOpen as [$bid, $title, $cat, $plat, $budget, $delivType, $daysAgo]) {
            Database::execute(
                "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, follower_range, deliverable_type, retention_hours, deadline, status, selected_creator_id, created_at)
                 VALUES (?, ?, 'Simulated demonstration sponsorship showcase for CreatorTrust prototype.', '1 published post retained for 24h verification.', ?, ?, ?, '10K-100K', ?, 24, DATE_ADD(CURDATE(), INTERVAL 20 DAY), 'APPROVED', NULL, DATE_SUB(NOW(), INTERVAL ? DAY))",
                [$bid, $title, $budget, $plat, $cat, $delivType, $daysAgo]
            );
        }

        // Add Creator #4 Applications across the 7 new brands (distinct statuses & dates)
        $extApps = [
            [$samId, 'Samsung Galaxy Watch Ultra Creator Test [Demo]', 'Tech & Gadgets', 'youtube', 68000, 'ACCEPTED', 'FUNDS_HELD', 2, 'Full weekend battery & dual-frequency GPS accuracy review.'],
            [$boatId, 'boAt Rockerz Pro Creator Desk Feature [Demo]', 'Audio & Wearables', 'instagram', 25000, 'PENDING', 'APPROVED', 4, 'Editing desk wireless audio latency test reel.'],
            [$pumaId, 'Puma Palermo Streetwear Styling Reel [Demo]', 'Sportswear & Fitness', 'instagram', 42000, 'ACCEPTED', 'SETTLED', 8, '3 retro terrace sneaker outfit pairings.'],
            [$lakmeId, 'Lakmé Eyeconic Smudge-Proof Vlog [Demo]', 'Beauty and Makeup', 'instagram', 31500, 'PENDING', 'APPROVED', 11, '12-hour studio shoot smudge wear test.'],
            [$minId, 'Minimalist Salicylic Cleanser 14-Day Log [Demo]', 'Skincare and Personal Care', 'youtube', 29500, 'ACCEPTED', 'SETTLED', 18, 'Ingredient concentration explainer with skin texture check-ins.'],
            [$cokeId, 'Coca-Cola Studio Music Night Behind-the-Scenes [Demo]', 'Beverages & Lifestyle', 'youtube', 54000, 'PENDING', 'APPROVED', 26, 'Studio jam night with chilled glass bottles.'],
            [$mynId, 'Myntra Festive Kurtas & Fusion Wear Guide [Demo]', 'Fashion and Lifestyle', 'instagram', 46000, 'REJECTED', 'APPROVED', 5, 'Festive capsule wardrobe pairings under ₹5,000.'],
        ];
        foreach ($extApps as [$bid, $title, $cat, $plat, $budget, $appStatus, $campStatus, $daysAgo, $pitch]) {
            $selCreator = ($appStatus === 'ACCEPTED') ? 4 : null;
            Database::execute(
                "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, follower_range, deliverable_type, retention_hours, deadline, status, selected_creator_id, created_at, updated_at)
                 VALUES (?, ?, 'Simulated demonstration sponsorship showcase for CreatorTrust prototype.', 'Publish agreed deliverable and maintain 24h live visibility.', ?, ?, ?, '10K-100K', 'Creator Integration', 24, DATE_ADD(CURDATE(), INTERVAL 16 DAY), ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY), DATE_SUB(NOW(), INTERVAL ? DAY))",
                [$bid, $title, $budget, $plat, $cat, $campStatus, $selCreator, $daysAgo, $daysAgo]
            );
            $cid = (int)Database::lastInsertId();
            Database::execute(
                "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, created_at, responded_at)
                 VALUES (?, 4, 'APPLICATION', ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY), ?)",
                [$cid, $budget, $pitch, $appStatus, $daysAgo, $appStatus === 'PENDING' ? null : date('Y-m-d H:i:s', strtotime("-{$daysAgo} days"))]
            );
            if ($appStatus === 'ACCEPTED') {
                $etStatus = ($campStatus === 'SETTLED') ? 'RELEASED' : 'HELD';
                $txType = ($campStatus === 'SETTLED') ? 'RELEASE_SIMULATED' : 'DEPOSIT_SIMULATED';
                Database::execute(
                    "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, status, reference_code, notes, created_at)
                     VALUES (?, ?, 4, ?, ?, ?, ?, 'Simulated demo escrow entry', DATE_SUB(NOW(), INTERVAL ? DAY))",
                    [$cid, $bid, $txType, $budget, $etStatus, 'ESC-EXT-' . $cid, $daysAgo]
                );
            }
        }

        // Add Pending Invitations from Samsung, Puma, and Minimalist for Brand Invitations diversity
        $extInvs = [
            [$samId, 'Samsung Galaxy Buds3 Pro Studio Invite [Demo]', 'Tech & Gadgets', 'youtube', 48000, 'PENDING', 'OFFERED', 1, 'Direct brand invitation: highlight spatial audio & translation features.'],
            [$pumaId, 'Puma Deviate Nitro Track Challenge Invite [Demo]', 'Sportswear & Fitness', 'instagram', 44000, 'PENDING', 'OFFERED', 2, 'Invited to share your 5K track tempo run wearing Nitro trainers.'],
            [$minId, 'Minimalist SPF 50 Sunstick Launch Invite [Demo]', 'Skincare and Personal Care', 'youtube', 33000, 'PENDING', 'OFFERED', 3, 'Direct creator invite for zero-white-cast outdoor SPF test.'],
        ];
        foreach ($extInvs as [$bid, $title, $cat, $plat, $budget, $invStatus, $campStatus, $daysAgo, $msg]) {
            Database::execute(
                "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, follower_range, deliverable_type, retention_hours, deadline, status, selected_creator_id, created_at, updated_at)
                 VALUES (?, ?, 'Simulated demonstration invitation for CreatorTrust showcase.', 'Complete sponsored asset delivery within campaign timeline.', ?, ?, ?, '10K-100K', 'Sponsored Deliverable', 24, DATE_ADD(CURDATE(), INTERVAL 14 DAY), ?, 4, DATE_SUB(NOW(), INTERVAL ? DAY), DATE_SUB(NOW(), INTERVAL ? DAY))",
                [$bid, $title, $budget, $plat, $cat, $campStatus, $daysAgo, $daysAgo]
            );
            $cid = (int)Database::lastInsertId();
            Database::execute(
                "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, created_at)
                 VALUES (?, 4, 'INVITATION', ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY))",
                [$cid, $budget, $msg, $invStatus, $daysAgo]
            );
        }
    }

    $pdo->commit();
    echo json_encode([
        'cleaned_e2e_campaigns' => count($dupIds),
        'apps_creator4' => Database::fetch("SELECT COUNT(*) c FROM campaign_offers WHERE creator_id=4 AND offer_type='APPLICATION'")['c'],
        'invs_creator4' => Database::fetch("SELECT COUNT(*) c FROM campaign_offers WHERE creator_id=4 AND offer_type='INVITATION'")['c'],
        'open_discover' => Database::fetch("SELECT COUNT(*) c FROM campaigns WHERE status='APPROVED' AND selected_creator_id IS NULL")['c'],
    ], JSON_PRETTY_PRINT) . "\n";
} catch (Exception $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}
