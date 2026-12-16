<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * Safe incremental MySQL migration for CreatorTrust Platform Commission, Configurable GST, Revenue Ledger & Invoices.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] Database not connected.\n");
    exit(1);
}

$pdo = Database::getConnection();

function colExists(PDO $pdo, string $table, string $column): bool {
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
    );
    $st->execute([$table, $column]);
    return (int)$st->fetchColumn() > 0;
}

try {
    $addCols = [
        'base_amount' => "ALTER TABLE escrow_payment_orders ADD COLUMN base_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00 AFTER amount",
        'platform_fee_pct' => "ALTER TABLE escrow_payment_orders ADD COLUMN platform_fee_pct DECIMAL(5, 2) NOT NULL DEFAULT 5.00 AFTER base_amount",
        'platform_fee_amount' => "ALTER TABLE escrow_payment_orders ADD COLUMN platform_fee_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00 AFTER platform_fee_pct",
        'gst_rate_pct' => "ALTER TABLE escrow_payment_orders ADD COLUMN gst_rate_pct DECIMAL(5, 2) NOT NULL DEFAULT 18.00 AFTER platform_fee_amount",
        'gst_amount' => "ALTER TABLE escrow_payment_orders ADD COLUMN gst_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00 AFTER gst_rate_pct",
        'total_payable_amount' => "ALTER TABLE escrow_payment_orders ADD COLUMN total_payable_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00 AFTER gst_amount",
        'invoice_number' => "ALTER TABLE escrow_payment_orders ADD COLUMN invoice_number VARCHAR(64) NULL AFTER tx_reference",
    ];
    foreach ($addCols as $col => $ddl) {
        if (!colExists($pdo, 'escrow_payment_orders', $col)) {
            $pdo->exec($ddl);
        }
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS platform_settings (
            setting_key VARCHAR(64) PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL,
            description VARCHAR(255) NULL,
            updated_by INT UNSIGNED NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $defaults = [
        ['platform_fee_pct', '5.00', 'Initial CreatorTrust platform service fee percentage charged to brand on collaboration budget'],
        ['gst_rate_pct', '18.00', 'Configurable GST rate percentage applied on platform service fee (illustrative demo default 18%)'],
        ['gst_demo_mode', '1', '1 = Illustrative Demo Tax Breakdown only (not a statutory GST tax invoice); 0 = Configured GST registration'],
        ['gstin_number', '', 'Optional registered GSTIN number configured by administrator'],
    ];
    $insSet = $pdo->prepare("INSERT IGNORE INTO platform_settings (setting_key, setting_value, description) VALUES (?, ?, ?)");
    foreach ($defaults as $d) {
        $insSet->execute($d);
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS platform_revenue_ledger (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            campaign_id INT UNSIGNED NOT NULL,
            payment_order_id INT UNSIGNED NULL,
            brand_id INT UNSIGNED NOT NULL,
            creator_id INT UNSIGNED NULL,
            entry_type ENUM('PLATFORM_COMMISSION', 'GST_COLLECTED', 'COMMISSION_REVERSED', 'GST_REVERSED') NOT NULL,
            base_amount DECIMAL(10, 2) NOT NULL,
            rate_pct DECIMAL(5, 2) NOT NULL,
            amount DECIMAL(10, 2) NOT NULL,
            payment_mode VARCHAR(32) NOT NULL DEFAULT 'DEMO_SIMULATED',
            is_demo TINYINT(1) NOT NULL DEFAULT 1,
            reference_code VARCHAR(64) NOT NULL,
            notes VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
            FOREIGN KEY (payment_order_id) REFERENCES escrow_payment_orders(id) ON DELETE SET NULL,
            FOREIGN KEY (brand_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE SET NULL,
            UNIQUE KEY uniq_prl_order_type (payment_order_id, entry_type),
            INDEX idx_prl_type_date (entry_type, created_at),
            INDEX idx_prl_camp (campaign_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS payment_invoices (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            invoice_number VARCHAR(64) NOT NULL UNIQUE,
            campaign_id INT UNSIGNED NOT NULL,
            payment_order_id INT UNSIGNED NULL UNIQUE,
            brand_id INT UNSIGNED NOT NULL,
            creator_id INT UNSIGNED NULL,
            collaboration_amount DECIMAL(10, 2) NOT NULL,
            platform_fee_pct DECIMAL(5, 2) NOT NULL,
            platform_fee_amount DECIMAL(10, 2) NOT NULL,
            gst_rate_pct DECIMAL(5, 2) NOT NULL,
            gst_amount DECIMAL(10, 2) NOT NULL,
            total_payable_amount DECIMAL(10, 2) NOT NULL,
            payment_mode ENUM('RAZORPAY_TEST', 'DEMO_SIMULATED') NOT NULL DEFAULT 'DEMO_SIMULATED',
            is_demo TINYINT(1) NOT NULL DEFAULT 1,
            tax_disclaimer VARCHAR(255) NOT NULL,
            status ENUM('PAID', 'REFUNDED') NOT NULL DEFAULT 'PAID',
            issued_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
            FOREIGN KEY (payment_order_id) REFERENCES escrow_payment_orders(id) ON DELETE SET NULL,
            FOREIGN KEY (brand_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE SET NULL,
            INDEX idx_pi_camp (campaign_id),
            INDEX idx_pi_brand (brand_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    echo "[SUCCESS] Commission, GST settings, platform_revenue_ledger & payment_invoices migration completed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "[FAIL] Migration error: " . $e->getMessage() . "\n");
    exit(1);
}
