<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Audited Notification Cleanup & Deduplication Script
 * Safely removes orphan notifications for deleted campaigns, automated E2E test artifacts,
 * and exact duplicate notification rows while preserving legitimate transaction and dispute history.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] Database unavailable.\n");
    exit(1);
}

$existingCampIds = array_flip(array_map(fn($r) => (int)$r['id'], Database::query("SELECT id FROM campaigns")));
$allRows = Database::query("SELECT * FROM notifications ORDER BY id DESC");

$deleteIds = [];
$seenUnique = [];

foreach ($allRows as $r) {
    $id = (int)$r['id'];
    $uid = (int)$r['user_id'];
    $type = strtolower(trim((string)($r['type'] ?? 'system')));
    $title = trim((string)($r['title'] ?? ''));
    $msg = trim((string)($r['message'] ?? ''));
    $link = trim((string)($r['link'] ?? ''));

    // 1. Identify explicit E2E / synthetic audit test churn
    $isTestArtifact = (
        str_contains($msg, 'E2E ')
        || str_contains($msg, 'Dispute Test Campaign')
        || str_contains($msg, 'Test Refund Campaign')
        || str_contains($msg, 'Brand suspension')
        || str_contains($msg, 'E2E suspend')
        || str_contains($msg, 'Pending KYC review for high-budget')
        || str_contains($msg, 'Admin Hold Cancel Audit')
        || str_contains($msg, 'Workflow Test')
        || str_contains($msg, 'Escrow Card Redesign')
        || str_contains($msg, 'Auto Verify Test')
    );

    // 2. Identify orphan campaign notifications pointing to deleted campaigns
    $isOrphanCampaign = false;
    if (preg_match('/campaigns\/view\.php\?id=(\d+)/', $link, $m) || preg_match('/contracts\.php\?id=(\d+)/', $link, $m)) {
        if (!isset($existingCampIds[(int)$m[1]])) {
            $isOrphanCampaign = true;
        }
    }

    if ($isTestArtifact || $isOrphanCampaign) {
        $deleteIds[] = $id;
        continue;
    }

    // 3. Deduplicate repeated system status churn (Account Activated/Suspended/Flagged) & exact duplicate messages
    $dedupKey = ($type === 'system' && in_array($title, ['Account Activated', 'Account Suspended', 'Account Flagged for Review'], true))
        ? ($uid . '|SYS|' . $title)
        : ($uid . '|' . $type . '|' . $title . '|' . $msg);

    if (isset($seenUnique[$dedupKey])) {
        $deleteIds[] = $id;
        continue;
    }
    $seenUnique[$dedupKey] = true;
}

if (!empty($deleteIds)) {
    $chunks = array_chunk($deleteIds, 100);
    foreach ($chunks as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        Database::execute("DELETE FROM notifications WHERE id IN ({$ph})", $chunk);
    }
}

$afterBrand2 = Database::fetch("SELECT COUNT(*) AS total, SUM(CASE WHEN is_read=0 THEN 1 ELSE 0 END) AS unread FROM notifications WHERE user_id = 2");
echo "[CLEANUP] Removed " . count($deleteIds) . " test/orphan/duplicate notification rows.\n";
echo "[AUDIT] Brand #2 now has total=" . (int)($afterBrand2['total'] ?? 0) . ", unread=" . (int)($afterBrand2['unread'] ?? 0) . " legitimate notifications.\n";

$remaining = Database::query("SELECT id, type, title, is_read, LEFT(message, 75) AS msg_preview FROM notifications WHERE user_id = 2 ORDER BY id DESC");
foreach ($remaining as $rm) {
    echo "  #{$rm['id']} [{$rm['type']} read={$rm['is_read']}] {$rm['title']} :: {$rm['msg_preview']}\n";
}
