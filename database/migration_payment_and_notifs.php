<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Payment Gateway, Awaiting Payment & Escrow Transaction Ledger Migration
 * Idempotently upgrades campaigns.status, escrow_transactions ENUMs/columns, and creates escrow_payment_orders.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] Database connection failed: " . (Database::getErrorMessage() ?? 'Unknown') . PHP_EOL);
    exit(1);
}

$pdo = Database::getConnection();

function pmEnsureCol(PDO $pdo, string $table, string $column, string $ddl): void {
    $stmt = $pdo->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $stmt->execute([$table, $column]);
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN {$ddl}");
        echo "[MIGRATED] Added {$table}.{$column}\n";
    }
}

try {
    // 1. Add AWAITING_PAYMENT to campaigns.status ENUM
    $campStatusCol = Database::fetch(
        "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'campaigns' AND COLUMN_NAME = 'status' LIMIT 1"
    );
    if ($campStatusCol && !str_contains((string)($campStatusCol['COLUMN_TYPE'] ?? ''), "'AWAITING_PAYMENT'")) {
        $pdo->exec(
            "ALTER TABLE `campaigns` MODIFY COLUMN status ENUM(
                'DRAFT','PENDING_APPROVAL','APPROVED','AWAITING_PAYMENT','REJECTED','CHANGES_REQUESTED',
                'OFFERED','ACCEPTED','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING',
                'REVIEW_REQUIRED','READY_FOR_RELEASE','SETTLED','CANCELLED'
            ) NOT NULL DEFAULT 'APPROVED'"
        );
        echo "[MIGRATED] Added 'AWAITING_PAYMENT' to campaigns.status ENUM\n";
    }

    // 2. Extend escrow_transactions ENUMs & payment metadata columns
    $txTypeCol = Database::fetch(
        "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'escrow_transactions' AND COLUMN_NAME = 'transaction_type' LIMIT 1"
    );
    if ($txTypeCol && !str_contains((string)($txTypeCol['COLUMN_TYPE'] ?? ''), "'PAYMENT_INITIATED'")) {
        $pdo->exec(
            "ALTER TABLE `escrow_transactions` MODIFY COLUMN transaction_type ENUM('PAYMENT_INITIATED','PAYMENT_FAILED','DEPOSIT_SIMULATED','RELEASE_SIMULATED','REFUND_SIMULATED') NOT NULL"
        );
        echo "[MIGRATED] Extended escrow_transactions.transaction_type ENUM\n";
    }

    $txStatusCol = Database::fetch(
        "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'escrow_transactions' AND COLUMN_NAME = 'status' LIMIT 1"
    );
    if ($txStatusCol && !str_contains((string)($txStatusCol['COLUMN_TYPE'] ?? ''), "'INITIATED'")) {
        $pdo->exec(
            "ALTER TABLE `escrow_transactions` MODIFY COLUMN status ENUM('INITIATED','FAILED','HELD','RELEASED','REFUNDED') NOT NULL DEFAULT 'HELD'"
        );
        echo "[MIGRATED] Extended escrow_transactions.status ENUM\n";
    }

    pmEnsureCol($pdo, 'escrow_transactions', 'payment_mode', "payment_mode VARCHAR(40) NULL AFTER reference_code");
    pmEnsureCol($pdo, 'escrow_transactions', 'gateway_order_id', "gateway_order_id VARCHAR(120) NULL AFTER payment_mode");
    pmEnsureCol($pdo, 'escrow_transactions', 'gateway_payment_id', "gateway_payment_id VARCHAR(120) NULL AFTER gateway_order_id");

    // 3. Create escrow_payment_orders table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS escrow_payment_orders (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            campaign_id INT UNSIGNED NOT NULL,
            brand_id INT UNSIGNED NOT NULL,
            creator_id INT UNSIGNED NULL,
            amount DECIMAL(10, 2) NOT NULL,
            currency VARCHAR(10) NOT NULL DEFAULT 'INR',
            gateway ENUM('RAZORPAY_TEST', 'DEMO_SIMULATED') NOT NULL DEFAULT 'DEMO_SIMULATED',
            payment_method VARCHAR(60) NOT NULL DEFAULT 'DEMO_PAYMENT',
            gateway_order_id VARCHAR(120) NULL,
            gateway_payment_id VARCHAR(120) NULL,
            gateway_signature VARCHAR(255) NULL,
            order_token VARCHAR(96) NOT NULL UNIQUE,
            tx_reference VARCHAR(64) NOT NULL UNIQUE,
            status ENUM('INITIATED', 'SUCCESS', 'FAILED') NOT NULL DEFAULT 'INITIATED',
            failure_reason VARCHAR(255) NULL,
            verified_at TIMESTAMP NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
            FOREIGN KEY (brand_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE SET NULL,
            INDEX idx_epo_camp_status (campaign_id, status),
            INDEX idx_epo_brand (brand_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "[MIGRATED] Verified table escrow_payment_orders\n";

    echo "[SUCCESS] Payment gateway & escrow schema migration completed.\n";
} catch (Exception $e) {
    fwrite(STDERR, "[FAIL] Migration error: " . $e->getMessage() . PHP_EOL);
    exit(1);
}
