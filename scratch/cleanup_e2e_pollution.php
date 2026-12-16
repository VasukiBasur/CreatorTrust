<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "DB disconnected\n");
    exit(1);
}

$rows = Database::query("SELECT id, title FROM campaigns WHERE brand_id = 2 AND (title LIKE 'E2E %' OR title LIKE 'Dispute Test Campaign Verification%')");
$deleted = 0;
foreach ($rows as $r) {
    $cid = (int)$r['id'];
    Database::execute("DELETE FROM notifications WHERE link LIKE ? OR message LIKE ?", ["%id={$cid}%", "%{$r['title']}%"]);
    Database::execute("DELETE FROM campaigns WHERE id = ?", [$cid]);
    $deleted++;
}
Database::execute("DELETE FROM notifications WHERE message LIKE '%E2E %' OR message LIKE '%Dispute Test Campaign%' OR message LIKE '%Brand suspension%' OR message LIKE '%E2E suspend%' OR message LIKE '%Pending KYC review for high-budget%'");
echo "Cleaned {$deleted} synthetic E2E campaigns from brand_id=2\n";
