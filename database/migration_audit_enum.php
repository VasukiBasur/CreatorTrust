<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

try {
    echo "Altering audit_logs entity_type enum...\n";
    Database::execute("ALTER TABLE audit_logs MODIFY COLUMN entity_type ENUM('campaign', 'escrow', 'deliverable', 'verification', 'settlement', 'user', 'system', 'offer', 'dispute') NOT NULL");
    echo "Successfully updated audit_logs table!\n";
} catch (Exception $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
}

