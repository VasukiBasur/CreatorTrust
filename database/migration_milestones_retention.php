<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Safe Incremental Migration: Payment Milestones & Post Retention Tracking
 * Preserves all existing records and relationships while extending schema for:
 *  - campaigns.preferred_payment_method, retention_days, end_date
 *  - campaign_milestones table (3-stage configurable milestones summing to 100%)
 *  - settlements.milestone_id & settlement_scope (safe unique per-milestone release locking)
 */

require_once __DIR__ . '/../config/database.php';

$pdo = Database::getConnection();
if (!$pdo) {
    echo "Migration failed: Unable to connect to MySQL database." . PHP_EOL;
    exit(1);
}

echo "Applying Payment Milestones & Post Retention migration..." . PHP_EOL;

$colMigrations = [
    ['campaigns', 'preferred_payment_method', "ALTER TABLE campaigns ADD COLUMN preferred_payment_method ENUM('SIMULATED_ESCROW','UPI_SIMULATED','BANK_TRANSFER_SIMULATED') NOT NULL DEFAULT 'SIMULATED_ESCROW' AFTER budget"],
    ['campaigns', 'retention_days', "ALTER TABLE campaigns ADD COLUMN retention_days INT UNSIGNED NOT NULL DEFAULT 0 AFTER retention_hours"],
    ['campaigns', 'end_date', "ALTER TABLE campaigns ADD COLUMN end_date DATE NULL AFTER start_date"],
    ['settlements', 'milestone_id', "ALTER TABLE settlements ADD COLUMN milestone_id INT UNSIGNED NULL AFTER campaign_id"],
    ['settlements', 'settlement_scope', "ALTER TABLE settlements ADD COLUMN settlement_scope ENUM('FULL','MILESTONE') NOT NULL DEFAULT 'FULL' AFTER milestone_id"],
];

foreach ($colMigrations as [$table, $col, $sql]) {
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
        exit(1);
    }
}

// Create campaign_milestones table safely
$pdo->exec("
    CREATE TABLE IF NOT EXISTS campaign_milestones (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        campaign_id INT UNSIGNED NOT NULL,
        milestone_order TINYINT UNSIGNED NOT NULL,
        title VARCHAR(140) NOT NULL,
        condition_code ENUM('APPLICATION_APPROVED','CONTENT_APPROVED','RETENTION_COMPLETED','CUSTOM') NOT NULL DEFAULT 'CUSTOM',
        condition_label VARCHAR(255) NOT NULL,
        percentage DECIMAL(5, 2) NOT NULL,
        amount DECIMAL(10, 2) NOT NULL,
        status ENUM('PENDING','ELIGIBLE','RELEASED','CANCELLED') NOT NULL DEFAULT 'PENDING',
        escrow_tx_id INT UNSIGNED NULL,
        released_by INT UNSIGNED NULL,
        released_at TIMESTAMP NULL,
        expected_release_date DATE NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
        FOREIGN KEY (escrow_tx_id) REFERENCES escrow_transactions(id) ON DELETE SET NULL,
        FOREIGN KEY (released_by) REFERENCES users(id) ON DELETE SET NULL,
        UNIQUE KEY uniq_camp_milestone_order (campaign_id, milestone_order),
        INDEX idx_ms_campaign_status (campaign_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "  [+] Ensured campaign_milestones table exists" . PHP_EOL;

// Update settlements unique constraint to allow per-milestone unique settlements while supporting FK on campaign_id
try {
    $indexes = $pdo->query("SHOW INDEX FROM settlements")->fetchAll();
    $hasNonUniqueCampIdx = false;
    $hasLegacyUniqueCamp = false;
    $hasMilestoneUnique = false;
    foreach ($indexes as $idx) {
        $kn = (string)($idx['Key_name'] ?? '');
        $nonUnique = (int)($idx['Non_unique'] ?? 1);
        $colName = (string)($idx['Column_name'] ?? '');
        if ($kn === 'idx_settlements_campaign') $hasNonUniqueCampIdx = true;
        if ($kn === 'campaign_id' && $nonUnique === 0 && $colName === 'campaign_id') $hasLegacyUniqueCamp = true;
        if ($kn === 'uniq_settlement_milestone') $hasMilestoneUnique = true;
    }
    if (!$hasNonUniqueCampIdx) {
        $pdo->exec("ALTER TABLE settlements ADD INDEX idx_settlements_campaign (campaign_id)");
        echo "  [+] Added settlements.idx_settlements_campaign" . PHP_EOL;
    }
    if ($hasLegacyUniqueCamp) {
        $pdo->exec("ALTER TABLE settlements DROP INDEX campaign_id");
        echo "  [+] Dropped legacy single-row UNIQUE index settlements.campaign_id" . PHP_EOL;
    }
    if (!$hasMilestoneUnique) {
        $pdo->exec("ALTER TABLE settlements ADD UNIQUE KEY uniq_settlement_milestone (milestone_id)");
        echo "  [+] Added UNIQUE constraint settlements.uniq_settlement_milestone" . PHP_EOL;
    }
} catch (Exception $e) {
    echo "  [!] Index update notice on settlements: " . $e->getMessage() . PHP_EOL;
}

// Backfill existing campaigns without milestones using default 10% / 40% / 50% milestone structure
// and compute states faithfully from current campaign & deliverable status
$existingCamps = $pdo->query("SELECT id, budget, status, selected_creator_id, deadline, retention_days, created_at FROM campaigns ORDER BY id ASC")->fetchAll();
$msCheckStmt = $pdo->prepare("SELECT COUNT(*) FROM campaign_milestones WHERE campaign_id = ?");
$msInsertStmt = $pdo->prepare(
    "INSERT INTO campaign_milestones
        (campaign_id, milestone_order, title, condition_code, condition_label, percentage, amount, status, released_at, expected_release_date)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);
$delivStmt = $pdo->prepare("SELECT status, brand_review_status, submitted_at, reviewed_at FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1");

$seededCount = 0;
foreach ($existingCamps as $c) {
    $cid = (int)$c['id'];
    $msCheckStmt->execute([$cid]);
    if ((int)$msCheckStmt->fetchColumn() > 0) {
        continue;
    }

    $budget = max(0.0, (float)$c['budget']);
    $p1 = 10.00;
    $p2 = 40.00;
    $p3 = 50.00;
    $a1 = round($budget * ($p1 / 100), 2);
    $a2 = round($budget * ($p2 / 100), 2);
    $a3 = round($budget - $a1 - $a2, 2);

    $st = strtoupper((string)($c['status'] ?? 'PENDING_APPROVAL'));
    $delivStmt->execute([$cid]);
    $deliv = $delivStmt->fetch() ?: null;

    $isSettled = ($st === 'SETTLED');
    $isCancelled = in_array($st, ['CANCELLED', 'REJECTED'], true);
    $hasCreator = !empty($c['selected_creator_id']);
    $isContentOk = $deliv && strtoupper((string)$deliv['status']) === 'VERIFIED' && strtoupper((string)($deliv['brand_review_status'] ?? '')) === 'APPROVED';

    $s1 = $isSettled ? 'RELEASED' : ($isCancelled ? 'CANCELLED' : ($hasCreator ? 'ELIGIBLE' : 'PENDING'));
    $s2 = $isSettled ? 'RELEASED' : ($isCancelled ? 'CANCELLED' : ($isContentOk ? 'ELIGIBLE' : 'PENDING'));
    $s3 = $isSettled ? 'RELEASED' : ($isCancelled ? 'CANCELLED' : ($st === 'READY_FOR_RELEASE' && (int)$c['retention_days'] === 0 ? 'ELIGIBLE' : 'PENDING'));

    $relAt = $isSettled ? ($c['created_at'] ?? date('Y-m-d H:i:s')) : null;
    $baseDeadline = !empty($c['deadline']) ? $c['deadline'] : date('Y-m-d', strtotime('+14 days'));
    $exp1 = !empty($c['deadline']) ? date('Y-m-d', strtotime($baseDeadline . ' -7 days')) : null;
    $exp2 = $baseDeadline;
    $rDays = (int)($c['retention_days'] ?? 0);
    $exp3 = date('Y-m-d', strtotime($baseDeadline . ' +' . ($rDays > 0 ? $rDays : 1) . ' days'));

    $msInsertStmt->execute([$cid, 1, 'Milestone 1: Application Approved', 'APPLICATION_APPROVED', 'Released after creator application/invitation acceptance', $p1, $a1, $s1, $relAt, $exp1]);
    $msInsertStmt->execute([$cid, 2, 'Milestone 2: Content Approved', 'CONTENT_APPROVED', 'Released after deliverable submission & brand approval', $p2, $a2, $s2, $relAt, $exp2]);
    $msInsertStmt->execute([$cid, 3, 'Milestone 3: Post Retention & Verification Completed', 'RETENTION_COMPLETED', 'Released after required post retention period & checks pass', $p3, $a3, $s3, $relAt, $exp3]);
    $seededCount++;
}
echo "  [+] Backfilled 3-stage milestones for {$seededCount} existing campaign(s)" . PHP_EOL;

// Give Brand #2's active demo collaborations realistic 30-day retention_days where 0 so Retention Tracker is visible out of the box
$pdo->exec("UPDATE campaigns SET retention_days = 30, end_date = COALESCE(end_date, DATE_ADD(deadline, INTERVAL 30 DAY)) WHERE brand_id = 2 AND retention_days = 0 AND id IN (1, 4, 85, 87, 121, 250)");
echo "  [+] Set 30-day post retention period on Brand #2 demo collaborations" . PHP_EOL;

echo "Payment Milestones & Retention migration completed successfully." . PHP_EOL;
