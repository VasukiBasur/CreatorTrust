<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Notification Hygiene Cleanup Script
 * Removes duplicate/spam test notifications and caps unread noise cleanly while preserving real transaction & dispute records.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] Database not connected.\n");
    exit(1);
}

$pdo = Database::getConnection();
$pdo->beginTransaction();

try {
    // 1. Delete exact duplicates per user (keep newest id)
    $delDupes = $pdo->exec("
        DELETE n1 FROM notifications n1
        INNER JOIN notifications n2
            ON n1.user_id = n2.user_id
           AND n1.title = n2.title
           AND n1.message = n2.message
           AND n1.id < n2.id
    ");

    // 2. Delete obvious automated E2E/test noise notifications and stale self-confirmation noise
    $delTest = $pdo->exec("
        DELETE FROM notifications
        WHERE title IN ('Application Submitted', 'New Brand Sponsorship Pending Review')
           OR message LIKE '%E2E%'
           OR title LIKE '%E2E%'
           OR message LIKE '%Full Upgrade Test%'
           OR message LIKE '%Milestone Test%'
    ");

    // 3. For every user, keep at most the 5 most recent unread notifications as unread; older ones become read (history preserved!)
    $users = Database::query("SELECT DISTINCT user_id FROM notifications WHERE is_read = 0");
    $markedRead = 0;
    foreach ($users as $u) {
        $uid = (int)$u['user_id'];
        $unreadRows = Database::query(
            "SELECT id FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC, id DESC",
            [$uid]
        );
        if (count($unreadRows) > 5) {
            $overflow = array_slice($unreadRows, 5);
            $ids = array_map(fn($r) => (int)$r['id'], $overflow);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id IN ($placeholders)");
            $stmt->execute($ids);
            $markedRead += $stmt->rowCount();
        }
    }

    $pdo->commit();
    echo "[SUCCESS] Cleaned notifications: deleted {$delDupes} duplicates, deleted {$delTest} stale/test rows, marked {$markedRead} older unread rows as read.\n";

    $summary = Database::query(
        "SELECT u.role, u.id, u.email, SUM(CASE WHEN n.is_read = 0 THEN 1 ELSE 0 END) AS unread_cnt, COUNT(n.id) AS total_cnt
         FROM users u
         LEFT JOIN notifications n ON n.user_id = u.id
         GROUP BY u.id, u.role, u.email
         ORDER BY u.role, u.id"
    );
    foreach ($summary as $s) {
        echo sprintf("  [%s #%d %s] unread=%d total=%d\n", $s['role'], $s['id'], $s['email'], (int)$s['unread_cnt'], (int)$s['total_cnt']);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "[FAIL] Cleanup failed: " . $e->getMessage() . "\n");
    exit(1);
}
