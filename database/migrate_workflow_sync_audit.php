<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Non-Destructive Schema Upgrade for Notification Linking & Workflow Integrity
 * Adds related_campaign_id and related_invitation_id to notifications while preserving all records.
 */

require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "Database connection failed.\n");
    exit(1);
}

$pdo = Database::getConnection();

$colCheck = function (string $table, string $col) use ($pdo): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$table, $col]);
    return (int)$stmt->fetchColumn() > 0;
};

$idxCheck = function (string $table, string $idx) use ($pdo): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
    $stmt->execute([$table, $idx]);
    return (int)$stmt->fetchColumn() > 0;
};

try {
    if (!$colCheck('notifications', 'related_campaign_id')) {
        $pdo->exec("ALTER TABLE notifications ADD COLUMN related_campaign_id INT UNSIGNED NULL AFTER link");
    }
    if (!$colCheck('notifications', 'related_invitation_id')) {
        $pdo->exec("ALTER TABLE notifications ADD COLUMN related_invitation_id INT UNSIGNED NULL AFTER related_campaign_id");
    }
    if (!$idxCheck('notifications', 'idx_notif_campaign')) {
        $pdo->exec("ALTER TABLE notifications ADD INDEX idx_notif_campaign (related_campaign_id)");
    }
    if (!$idxCheck('notifications', 'idx_notif_invitation')) {
        $pdo->exec("ALTER TABLE notifications ADD INDEX idx_notif_invitation (related_invitation_id)");
    }

    // Backfill structured IDs on existing notifications cleanly where links reference a campaign
    $rows = $pdo->query("SELECT id, link FROM notifications WHERE related_campaign_id IS NULL AND link IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    $upd = $pdo->prepare("UPDATE notifications SET related_campaign_id = ? WHERE id = ?");
    foreach ($rows as $r) {
        if (preg_match('/(?:view\.php|contracts\.php)\?(?:[^#]*&)?id=(\d+)/i', (string)$r['link'], $m)) {
            $upd->execute([(int)$m[1], (int)$r['id']]);
        }
    }

    echo "Workflow & notification migration completed cleanly.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
