<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * Idempotent migration to restore & extend configurable Platform Service Fee (default 5%),
 * GST on Platform Service Fee (default 18%), Platform Legal/GSTIN/Billing details,
 * and Brand-pays-charges-on-top fee calculation settings.
 */
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "Database connection failed.\n");
    exit(1);
}

$pdo = Database::getConnection();

function ctEnsureColumn(PDO $pdo, string $table, string $column, string $definition): void {
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
    if (!$stmt || !$stmt->fetch()) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        echo "Added {$table}.{$column}\n";
    }
}

try {
    ctEnsureColumn($pdo, 'escrow_payment_orders', 'platform_legal_name', "VARCHAR(180) NULL AFTER gst_amount");
    ctEnsureColumn($pdo, 'escrow_payment_orders', 'gstin_number', "VARCHAR(32) NULL AFTER platform_legal_name");
    ctEnsureColumn($pdo, 'escrow_payment_orders', 'platform_billing_address', "VARCHAR(255) NULL AFTER gstin_number");
    ctEnsureColumn($pdo, 'escrow_payment_orders', 'fee_calc_mode', "VARCHAR(32) NOT NULL DEFAULT 'BRAND_PAYS_ON_TOP' AFTER platform_billing_address");

    ctEnsureColumn($pdo, 'payment_invoices', 'platform_legal_name', "VARCHAR(180) NULL AFTER gst_amount");
    ctEnsureColumn($pdo, 'payment_invoices', 'gstin_number', "VARCHAR(32) NULL AFTER platform_legal_name");
    ctEnsureColumn($pdo, 'payment_invoices', 'platform_billing_address', "VARCHAR(255) NULL AFTER gstin_number");
    ctEnsureColumn($pdo, 'payment_invoices', 'fee_calc_mode', "VARCHAR(32) NOT NULL DEFAULT 'BRAND_PAYS_ON_TOP' AFTER platform_billing_address");

    $defaults = [
        ['platform_fee_pct', '5.00', 'Configurable CreatorTrust platform service fee percentage (initial demo default 5%)', true],
        ['gst_rate_pct', '18.00', 'Configurable GST rate percentage applied strictly on platform service fee (initial demo default 18%)', false],
        ['platform_legal_name', '', 'Registered legal/business entity name configured by administrator (empty when unconfigured)', false],
        ['gstin_number', '', 'Registered 15-character GSTIN configured by administrator (empty when unconfigured)', false],
        ['platform_billing_address', '', 'Registered billing address configured by administrator (empty when unconfigured)', false],
        ['fee_calc_mode', 'BRAND_PAYS_ON_TOP', 'Fee calculation setting: BRAND_PAYS_ON_TOP keeps creator escrow 100% intact', false],
        ['gst_demo_mode', '1', '1 = Simulated prototype tax assumption mode; 0 = Configured tax registration mode', false],
    ];

    $ins = $pdo->prepare(
        "INSERT INTO platform_settings (setting_key, setting_value, description, updated_by)
         VALUES (?, ?, ?, 1)
         ON DUPLICATE KEY UPDATE
            description = VALUES(description)"
    );
    $updFee = $pdo->prepare(
        "UPDATE platform_settings SET setting_value = ?, description = ? WHERE setting_key = 'platform_fee_pct'"
    );

    foreach ($defaults as [$k, $v, $desc, $forceDemoDefault]) {
        $ins->execute([$k, $v, $desc]);
        if ($forceDemoDefault) {
            // Set initial demo baseline to 5.00% platform service fee cleanly
            $updFee->execute([$v, $desc]);
        }
    }

    echo "Platform fee (5%) + GST (18%) & billing settings migration complete.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Migration error: " . $e->getMessage() . "\n");
    exit(1);
}
