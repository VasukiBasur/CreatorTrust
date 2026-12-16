<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * Normalize campaigns whose status erroneously claims FUNDS_HELD / READY_FOR_RELEASE
 * without any active HELD escrow_transactions row back to honest AWAITING_PAYMENT.
 */
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "Database unavailable.\n");
    exit(1);
}

$targets = Database::query(
    "SELECT c.id, c.title, c.status, c.budget
     FROM campaigns c
     WHERE c.status IN ('FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE')
       AND NOT EXISTS (
           SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD'
       )"
);

foreach ($targets as $row) {
    $cid = (int)$row['id'];
    Database::execute("UPDATE campaigns SET status = 'AWAITING_PAYMENT' WHERE id = ?", [$cid]);
    Database::execute(
        "UPDATE campaign_offers SET escrow_status = 'AWAITING_DEPOSIT' WHERE campaign_id = ? AND status = 'ACCEPTED'",
        [$cid]
    );
    Database::execute(
        "UPDATE campaign_milestones SET status = 'PENDING' WHERE campaign_id = ? AND status = 'ELIGIBLE'",
        [$cid]
    );
    echo "Normalized Campaign #{$cid} ({$row['title']}): {$row['status']} -> AWAITING_PAYMENT\n";
}

// Clear stale pre-milestone legacy FULL settlement on #85 so new funded milestones can settle accurately after deposit
Database::execute("DELETE FROM settlements WHERE campaign_id = 85 AND id = 68");
Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = 85 AND id IN (141, 142)");
echo "Normalized Campaign #85 legacy inconsistent records.\n";
