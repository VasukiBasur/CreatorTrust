<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * Safe idempotent migration for CreatorTrust Admin Payment, 10% Commission & Escrow v2.
 * Preserves all existing records.
 */
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "MySQL connection not available.\n");
    exit(1);
}

$pdo = Database::getConnection();

function ensureColumn(PDO $pdo, string $table, string $column, string $ddl): void {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$table, $column]);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$ddl}");
        echo "Added {$table}.{$column}\n";
    }
}

function ensureIndex(PDO $pdo, string $table, string $indexName, string $ddl): void {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
    $stmt->execute([$table, $indexName]);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `{$table}` ADD {$ddl}");
        echo "Added index {$table}.{$indexName}\n";
    }
}

// 1. Default Platform Commission = 10.00% (configurable by Admin)
$curFeeRow = Database::fetch("SELECT setting_value FROM platform_settings WHERE setting_key = 'platform_fee_pct' LIMIT 1");
if (!$curFeeRow) {
    Database::execute(
        "INSERT INTO platform_settings (setting_key, setting_value, description, updated_by)
         VALUES ('platform_fee_pct', '10.00', 'Initial CreatorTrust platform commission percentage (default 10%, configurable by admin)', 1)"
    );
    echo "Inserted default platform_fee_pct = 10.00\n";
} elseif ((float)$curFeeRow['setting_value'] === 5.0) {
    Database::execute(
        "UPDATE platform_settings SET setting_value = '10.00', description = 'Initial CreatorTrust platform commission percentage (default 10%, configurable by admin)' WHERE setting_key = 'platform_fee_pct'"
    );
    echo "Updated initial platform_fee_pct from 5.00 to 10.00\n";
}

// 2. Campaigns columns for snapshotted commission rate & refund request queue
ensureColumn($pdo, 'campaigns', 'commission_pct', "DECIMAL(5,2) NOT NULL DEFAULT 10.00 AFTER budget");
ensureColumn($pdo, 'campaigns', 'refund_requested', "TINYINT(1) NOT NULL DEFAULT 0 AFTER commission_pct");
ensureColumn($pdo, 'campaigns', 'refund_reason', "VARCHAR(255) NULL AFTER refund_requested");
ensureColumn($pdo, 'campaigns', 'refund_requested_at', "TIMESTAMP NULL AFTER refund_reason");

// 3. Escrow transactions audit breakdown columns
ensureColumn($pdo, 'escrow_transactions', 'milestone_id', "INT UNSIGNED NULL AFTER creator_id");
ensureColumn($pdo, 'escrow_transactions', 'gross_amount', "DECIMAL(10,2) NULL AFTER amount");
ensureColumn($pdo, 'escrow_transactions', 'commission_amount', "DECIMAL(10,2) NULL AFTER gross_amount");
ensureColumn($pdo, 'escrow_transactions', 'commission_pct', "DECIMAL(5,2) NULL AFTER commission_amount");

// 4. Platform revenue ledger milestone tracking & duplicate-commission constraints
ensureColumn($pdo, 'platform_revenue_ledger', 'milestone_id', "INT UNSIGNED NULL AFTER payment_order_id");
ensureColumn($pdo, 'platform_revenue_ledger', 'escrow_tx_id', "INT UNSIGNED NULL AFTER milestone_id");
ensureIndex($pdo, 'platform_revenue_ledger', 'uniq_prl_milestone_type', "UNIQUE KEY `uniq_prl_milestone_type` (`milestone_id`, `entry_type`)");
ensureIndex($pdo, 'platform_revenue_ledger', 'uniq_prl_reference', "UNIQUE KEY `uniq_prl_reference` (`reference_code`)");

echo "Migration complete.\n";
