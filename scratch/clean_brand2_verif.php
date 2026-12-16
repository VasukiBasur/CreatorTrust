<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

// Ensure camp#85 (2/3 VERIFYING) has chk#3 as PENDING instead of contradictory VERIFIED
Database::execute(
    "UPDATE verification_logs
     SET status = 'PENDING', http_status_code = NULL, ip_resolved = NULL, response_time_ms = NULL, executed_at = NULL,
         response_summary = 'Scheduled retention verification check at 24-hour interval.', raw_headers = NULL
     WHERE id = 112 AND campaign_id = 85 AND check_number = 3"
);

// Ensure camp#87 (1/3 FAILED) has realistic transition: chk#1 VERIFIED -> chk#2 FAILED (404 Removed) -> chk#3 PENDING
Database::execute(
    "UPDATE verification_logs
     SET status = 'FAILED', http_status_code = 404, response_summary = 'HTTP 404 — Content missing or deleted during scheduled Hour 12 retention check.',
         error_details = 'Content returned HTTP 404 Not Found.'
     WHERE id = 114 AND campaign_id = 87 AND check_number = 2"
);
Database::execute(
    "UPDATE verification_logs
     SET status = 'PENDING', http_status_code = NULL, ip_resolved = NULL, response_time_ms = NULL, executed_at = NULL,
         response_summary = 'Scheduled Hour 24 retention check awaiting review.', raw_headers = NULL
     WHERE id = 115 AND campaign_id = 87 AND check_number = 3"
);

echo "Aligned brand #2 verification_logs with deliverable states.\n";
