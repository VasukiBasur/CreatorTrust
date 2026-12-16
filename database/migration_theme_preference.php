<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * Safe incremental migration adding per-account theme_preference ('light' | 'dark') to users table.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] Database not connected.\n");
    exit(1);
}

$pdo = Database::getConnection();
$st = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'theme_preference'");
$st->execute();
if ((int)$st->fetchColumn() === 0) {
    $pdo->exec("ALTER TABLE users ADD COLUMN theme_preference ENUM('light', 'dark') NOT NULL DEFAULT 'light' AFTER simulated_balance");
}

echo "[SUCCESS] users.theme_preference migration ready.\n";
