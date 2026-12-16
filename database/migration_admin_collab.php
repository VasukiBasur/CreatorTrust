<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Safe Incremental Database Migration
 * Adds Admin Governance, Creator-Brand Collaboration, and Dispute features.
 */

require_once 'c:/Users/Admin/OneDrive/Project/CollabVault/config/database.php';

$pdo = Database::getConnection();
if (!$pdo) {
    echo "Migration failed: Unable to connect to MySQL database." . PHP_EOL;
    exit(1);
}

echo "Applying migration..." . PHP_EOL;

// 1. In `users` table: add status column
try {
    $cols = $pdo->query("SHOW COLUMNS FROM users LIKE 'status'")->fetchAll();
    if (empty($cols)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN status ENUM('ACTIVE', 'SUSPENDED', 'FLAGGED') NOT NULL DEFAULT 'ACTIVE' AFTER role");
        echo "  [+] Added 'status' column to users table." . PHP_EOL;
    } else {
        echo "  [.] 'status' column already exists in users table." . PHP_EOL;
    }
} catch (Exception $e) {
    echo "  [!] Error on users.status: " . $e->getMessage() . PHP_EOL;
}

// 2. In `campaigns` table: extend status enum and add category, follower_range, requirements, admin_notes
try {
    // Extend campaigns status enum
    $pdo->exec("ALTER TABLE campaigns MODIFY COLUMN status ENUM(
        'DRAFT',
        'PENDING_APPROVAL',
        'APPROVED',
        'REJECTED',
        'CHANGES_REQUESTED',
        'OFFERED',
        'ACCEPTED',
        'FUNDS_HELD',
        'CONTENT_SUBMITTED',
        'VERIFYING',
        'REVIEW_REQUIRED',
        'READY_FOR_RELEASE',
        'SETTLED',
        'CANCELLED'
    ) NOT NULL DEFAULT 'PENDING_APPROVAL'");
    echo "  [+] Extended campaigns.status ENUM." . PHP_EOL;

    // Check & add category
    $hasCol = $pdo->query("SHOW COLUMNS FROM campaigns LIKE 'category'")->fetchAll();
    if (empty($hasCol)) {
        $pdo->exec("ALTER TABLE campaigns ADD COLUMN category VARCHAR(100) NOT NULL DEFAULT 'General' AFTER platform");
        echo "  [+] Added 'category' column to campaigns table." . PHP_EOL;
    }

    // Check & add follower_range
    $hasCol = $pdo->query("SHOW COLUMNS FROM campaigns LIKE 'follower_range'")->fetchAll();
    if (empty($hasCol)) {
        $pdo->exec("ALTER TABLE campaigns ADD COLUMN follower_range VARCHAR(50) NOT NULL DEFAULT 'Any' AFTER category");
        echo "  [+] Added 'follower_range' column to campaigns table." . PHP_EOL;
    }

    // Check & add requirements
    $hasCol = $pdo->query("SHOW COLUMNS FROM campaigns LIKE 'requirements'")->fetchAll();
    if (empty($hasCol)) {
        $pdo->exec("ALTER TABLE campaigns ADD COLUMN requirements TEXT NULL AFTER description");
        echo "  [+] Added 'requirements' column to campaigns table." . PHP_EOL;
    }

    // Check & add admin_notes
    $hasCol = $pdo->query("SHOW COLUMNS FROM campaigns LIKE 'admin_notes'")->fetchAll();
    if (empty($hasCol)) {
        $pdo->exec("ALTER TABLE campaigns ADD COLUMN admin_notes TEXT NULL AFTER requirements");
        echo "  [+] Added 'admin_notes' column to campaigns table." . PHP_EOL;
    }
} catch (Exception $e) {
    echo "  [!] Error on campaigns table: " . $e->getMessage() . PHP_EOL;
}

// 3. In `campaign_offers` table: add offer_type, extend status
try {
    $hasCol = $pdo->query("SHOW COLUMNS FROM campaign_offers LIKE 'offer_type'")->fetchAll();
    if (empty($hasCol)) {
        $pdo->exec("ALTER TABLE campaign_offers ADD COLUMN offer_type ENUM('INVITATION', 'APPLICATION') NOT NULL DEFAULT 'INVITATION' AFTER creator_id");
        echo "  [+] Added 'offer_type' column to campaign_offers table." . PHP_EOL;
    }

    $pdo->exec("ALTER TABLE campaign_offers MODIFY COLUMN status ENUM('PENDING', 'ACCEPTED', 'DECLINED', 'REJECTED', 'EXPIRED') NOT NULL DEFAULT 'PENDING'");
    echo "  [+] Extended campaign_offers.status ENUM." . PHP_EOL;
} catch (Exception $e) {
    echo "  [!] Error on campaign_offers table: " . $e->getMessage() . PHP_EOL;
}

// 4. In `notifications` table: extend type enum
try {
    $pdo->exec("ALTER TABLE notifications MODIFY COLUMN type ENUM('offer', 'campaign', 'verification', 'escrow', 'settlement', 'system', 'dispute') NOT NULL DEFAULT 'system'");
    echo "  [+] Extended notifications.type ENUM." . PHP_EOL;
} catch (Exception $e) {
    echo "  [!] Error on notifications table: " . $e->getMessage() . PHP_EOL;
}

// 5. In `disputes` table: add deliverable_id if not present
try {
    $hasCol = $pdo->query("SHOW COLUMNS FROM disputes LIKE 'deliverable_id'")->fetchAll();
    if (empty($hasCol)) {
        $pdo->exec("ALTER TABLE disputes ADD COLUMN deliverable_id INT UNSIGNED NULL AFTER campaign_id");
        echo "  [+] Added 'deliverable_id' column to disputes table." . PHP_EOL;
    }
} catch (Exception $e) {
    echo "  [!] Error on disputes table: " . $e->getMessage() . PHP_EOL;
}

echo "Migration completed successfully!" . PHP_EOL;

