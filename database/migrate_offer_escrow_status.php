<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * Idempotent migration adding campaign_offers.escrow_status
 * (NOT_REQUIRED, AWAITING_DEPOSIT, FUNDED, FAILED) without duplicating tables.
 */
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "MySQL connection unavailable.\n");
    exit(1);
}

$cols = Database::query("SHOW COLUMNS FROM campaign_offers LIKE 'escrow_status'");
if (empty($cols)) {
    Database::execute(
        "ALTER TABLE campaign_offers ADD COLUMN escrow_status ENUM('NOT_REQUIRED', 'AWAITING_DEPOSIT', 'FUNDED', 'FAILED') NOT NULL DEFAULT 'NOT_REQUIRED' AFTER status"
    );
    echo "Added column campaign_offers.escrow_status\n";
} else {
    echo "Column campaign_offers.escrow_status already exists\n";
}

Database::execute(
    "UPDATE campaign_offers co
     SET co.escrow_status = 'FUNDED'
     WHERE co.status = 'ACCEPTED'
       AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = co.campaign_id AND et.status IN ('HELD', 'RELEASED'))"
);
Database::execute(
    "UPDATE campaign_offers co
     SET co.escrow_status = 'AWAITING_DEPOSIT'
     WHERE co.status = 'ACCEPTED' AND co.escrow_status != 'FUNDED'"
);
Database::execute(
    "UPDATE campaign_offers
     SET escrow_status = 'NOT_REQUIRED'
     WHERE status != 'ACCEPTED'"
);

echo "Backfill complete.\n";
