<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Safe Incremental Database Migration for Brand Dashboard
 * Adds optional columns to users, campaigns, deliverables, and disputes without disturbing existing data.
 */

require_once __DIR__ . '/../config/database.php';

$pdo = Database::getConnection();
if (!$pdo) {
    echo "Migration failed: Unable to connect to MySQL database." . PHP_EOL;
    exit(1);
}

echo "Applying Brand Dashboard schema extensions..." . PHP_EOL;

$migrations = [
    // Users: brand profile & creator discovery metadata
    ['users', 'industry', "ALTER TABLE users ADD COLUMN industry VARCHAR(120) NULL AFTER bio"],
    ['users', 'website', "ALTER TABLE users ADD COLUMN website VARCHAR(255) NULL AFTER industry"],
    ['users', 'contact_phone', "ALTER TABLE users ADD COLUMN contact_phone VARCHAR(40) NULL AFTER website"],
    ['users', 'social_links', "ALTER TABLE users ADD COLUMN social_links TEXT NULL AFTER contact_phone"],
    ['users', 'followers_count', "ALTER TABLE users ADD COLUMN followers_count INT UNSIGNED NULL AFTER social_links"],
    ['users', 'engagement_rate', "ALTER TABLE users ADD COLUMN engagement_rate DECIMAL(5,2) NULL AFTER followers_count"],
    ['users', 'niche', "ALTER TABLE users ADD COLUMN niche VARCHAR(100) NULL AFTER engagement_rate"],

    // Campaigns: detailed brand brief & banner upload
    ['campaigns', 'product_name', "ALTER TABLE campaigns ADD COLUMN product_name VARCHAR(150) NULL AFTER title"],
    ['campaigns', 'creators_required', "ALTER TABLE campaigns ADD COLUMN creators_required INT UNSIGNED NOT NULL DEFAULT 1 AFTER budget"],
    ['campaigns', 'target_audience', "ALTER TABLE campaigns ADD COLUMN target_audience VARCHAR(255) NULL AFTER follower_range"],
    ['campaigns', 'min_followers', "ALTER TABLE campaigns ADD COLUMN min_followers VARCHAR(80) NULL AFTER target_audience"],
    ['campaigns', 'engagement_requirement', "ALTER TABLE campaigns ADD COLUMN engagement_requirement VARCHAR(120) NULL AFTER min_followers"],
    ['campaigns', 'start_date', "ALTER TABLE campaigns ADD COLUMN start_date DATE NULL AFTER retention_hours"],
    ['campaigns', 'guidelines', "ALTER TABLE campaigns ADD COLUMN guidelines TEXT NULL AFTER requirements"],
    ['campaigns', 'banner_url', "ALTER TABLE campaigns ADD COLUMN banner_url VARCHAR(255) NULL AFTER guidelines"],
    ['campaigns', 'is_locked', "ALTER TABLE campaigns ADD COLUMN is_locked TINYINT(1) NOT NULL DEFAULT 0 AFTER status"],
    ['campaigns', 'locked_at', "ALTER TABLE campaigns ADD COLUMN locked_at TIMESTAMP NULL AFTER is_locked"],
    ['campaigns', 'locked_by', "ALTER TABLE campaigns ADD COLUMN locked_by INT UNSIGNED NULL AFTER locked_at"],

    // Deliverables: brand review & revision history (separate from system verification status)
    ['deliverables', 'brand_review_status', "ALTER TABLE deliverables ADD COLUMN brand_review_status ENUM('PENDING','APPROVED','REVISION_REQUESTED') NOT NULL DEFAULT 'PENDING' AFTER status"],
    ['deliverables', 'brand_review_notes', "ALTER TABLE deliverables ADD COLUMN brand_review_notes TEXT NULL AFTER brand_review_status"],
    ['deliverables', 'revision_history', "ALTER TABLE deliverables ADD COLUMN revision_history TEXT NULL AFTER brand_review_notes"],
    ['deliverables', 'reviewed_at', "ALTER TABLE deliverables ADD COLUMN reviewed_at TIMESTAMP NULL AFTER revision_history"],

    // Disputes: evidence attachment filename stored securely under uploads/evidence/
    ['disputes', 'evidence_file', "ALTER TABLE disputes ADD COLUMN evidence_file VARCHAR(255) NULL AFTER details"],
];

foreach ($migrations as [$table, $col, $sql]) {
    try {
        $exists = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE '{$col}'")->fetchAll();
        if (empty($exists)) {
            $pdo->exec($sql);
            echo "  [+] Added {$table}.{$col}" . PHP_EOL;
        } else {
            echo "  [.] {$table}.{$col} already exists" . PHP_EOL;
        }
    } catch (Exception $e) {
        echo "  [!] Error on {$table}.{$col}: " . $e->getMessage() . PHP_EOL;
    }
}

// Populate realistic default metrics on existing active creators where NULL so filters/cards have rich real DB values
$creatorSeeds = [
    4  => ['niche' => 'Tech & Gadgets', 'followers_count' => 185000, 'engagement_rate' => 6.40],
    5  => ['niche' => 'Fashion & Lifestyle', 'followers_count' => 142000, 'engagement_rate' => 5.80],
    6  => ['niche' => 'Developer & Open Source', 'followers_count' => 76000, 'engagement_rate' => 7.20],
    9  => ['niche' => 'Beauty & Skincare', 'followers_count' => 210000, 'engagement_rate' => 6.10],
    10 => ['niche' => 'Fitness & Wellness', 'followers_count' => 98000, 'engagement_rate' => 5.40],
    12 => ['niche' => 'Tech & Gadgets', 'followers_count' => 45000, 'engagement_rate' => 4.90],
    17 => ['niche' => 'Tech & Gadgets', 'followers_count' => 125000, 'engagement_rate' => 6.00],
];
$stmt = $pdo->prepare("UPDATE users SET niche = COALESCE(niche, ?), followers_count = COALESCE(followers_count, ?), engagement_rate = COALESCE(engagement_rate, ?) WHERE id = ? AND role = 'creator'");
foreach ($creatorSeeds as $cid => $vals) {
    $stmt->execute([$vals['niche'], $vals['followers_count'], $vals['engagement_rate'], $cid]);
}

// Populate helpful defaults for Brand #2, #3, #7, #8 if NULL
$brandSeeds = [
    2 => ['industry' => 'Consumer Electronics & Audio', 'website' => 'https://kavachaudio.in', 'contact_phone' => '+91 80 4123 7890'],
    3 => ['industry' => 'Food, Beverage & Botanicals', 'website' => 'https://chaipointbotanicals.in', 'contact_phone' => '+91 80 4982 3110'],
    7 => ['industry' => 'Developer Tools & SaaS', 'website' => 'https://techsutra.org', 'contact_phone' => '+91 80 4712 9001'],
    8 => ['industry' => 'Fashion & Artisanal Handlooms', 'website' => 'https://kalakriti.in', 'contact_phone' => '+91 80 4321 5600'],
];
$bStmt = $pdo->prepare("UPDATE users SET industry = COALESCE(industry, ?), website = COALESCE(website, ?), contact_phone = COALESCE(contact_phone, ?) WHERE id = ? AND role = 'brand'");
foreach ($brandSeeds as $bid => $bVals) {
    $bStmt->execute([$bVals['industry'], $bVals['website'], $bVals['contact_phone'], $bid]);
}

echo "Brand Dashboard migration finished." . PHP_EOL;
