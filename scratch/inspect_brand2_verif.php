<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

$camps = Database::query("SELECT id, title, platform, status, selected_creator_id FROM campaigns WHERE brand_id = 2 ORDER BY id ASC");
echo "Brand #2 campaigns:\n";
foreach ($camps as $c) {
    echo "  #{$c['id']} | {$c['platform']} | {$c['status']} | creator={$c['selected_creator_id']} | {$c['title']}\n";
}

$delivs = Database::query(
    "SELECT d.id, d.campaign_id, d.creator_id, d.content_url, d.status, d.submitted_at, d.current_check_count, d.required_check_count
     FROM deliverables d INNER JOIN campaigns c ON d.campaign_id = c.id WHERE c.brand_id = 2 ORDER BY d.id ASC"
);
echo "\nDeliverables:\n";
foreach ($delivs as $d) {
    echo "  deliv#{$d['id']} camp#{$d['campaign_id']} st={$d['status']} chk={$d['current_check_count']}/{$d['required_check_count']} url={$d['content_url']}\n";
}

$logs = Database::query(
    "SELECT vl.id, vl.campaign_id, vl.deliverable_id, vl.check_number, vl.status, vl.http_status_code, vl.executed_at, vl.raw_headers, vl.response_summary
     FROM verification_logs vl INNER JOIN campaigns c ON vl.campaign_id = c.id WHERE c.brand_id = 2 ORDER BY vl.campaign_id ASC, vl.check_number ASC, vl.id ASC"
);
echo "\nVerification logs:\n";
foreach ($logs as $l) {
    $hasEv = (!empty($l['raw_headers']) && stripos($l['raw_headers'], 'Evidence-File:') !== false) ? $l['raw_headers'] : 'none';
    echo "  log#{$l['id']} camp#{$l['campaign_id']} deliv#{$l['deliverable_id']} chk#{$l['check_number']} st={$l['status']} http={$l['http_status_code']} exec={$l['executed_at']} ev=" . str_replace("\n", "|", $hasEv) . "\n";
}
