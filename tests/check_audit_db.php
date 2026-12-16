<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

$rows = Database::query("SELECT id, entity_type, action, ip_address, created_at FROM audit_logs WHERE id IN (1, 10, 50, 100, 150, 170, 180, 190, 198) ORDER BY id ASC");
foreach ($rows as $r) {
    echo sprintf("ID: %-4d | Type: %-12s | Action: %-25s | IP: %-15s | Time: %s\n",
        $r['id'], $r['entity_type'], $r['action'], $r['ip_address'] ?? 'NULL', $r['created_at']);
}
