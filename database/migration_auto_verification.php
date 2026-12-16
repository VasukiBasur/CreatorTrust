<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Automatic Verification, Playwright Snapshot & Retention Schema Migration
 * Idempotent migration adding link_verifications, content_snapshots, verification_jobs,
 * and automatic verification summary columns on deliverables.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] Database connection failed: " . (Database::getErrorMessage() ?? 'Unknown') . PHP_EOL);
    exit(1);
}

$pdo = Database::getConnection();

function avEnsureColumn(PDO $pdo, string $table, string $column, string $ddl): void {
    $stmt = $pdo->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $stmt->execute([$table, $column]);
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN {$ddl}");
        echo "[MIGRATED] Added {$table}.{$column}\n";
    }
}

try {
    // 0. Ensure campaigns.platform and deliverables.platform ENUMs include 'facebook'
    foreach (['campaigns', 'deliverables'] as $platTbl) {
        $colInfo = Database::fetch(
            "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'platform' LIMIT 1",
            [$platTbl]
        );
        if ($colInfo && !str_contains((string)($colInfo['COLUMN_TYPE'] ?? ''), "'facebook'")) {
            $pdo->exec("ALTER TABLE `{$platTbl}` MODIFY COLUMN platform ENUM('youtube','instagram','tiktok','facebook','x','linkedin') NOT NULL");
            echo "[MIGRATED] Added 'facebook' to {$platTbl}.platform ENUM\n";
        }
    }

    // 1. Extend deliverables with automatic verification telemetry summary columns
    avEnsureColumn($pdo, 'deliverables', 'link_status', "link_status ENUM('VERIFIED','INVALID_LINK','INACCESSIBLE','PENDING','FAILED') NOT NULL DEFAULT 'PENDING' AFTER status");
    avEnsureColumn($pdo, 'deliverables', 'link_http_code', "link_http_code SMALLINT UNSIGNED NULL AFTER link_status");
    avEnsureColumn($pdo, 'deliverables', 'link_last_checked_at', "link_last_checked_at TIMESTAMP NULL AFTER link_http_code");
    avEnsureColumn($pdo, 'deliverables', 'link_verification_summary', "link_verification_summary VARCHAR(255) NULL AFTER link_last_checked_at");
    avEnsureColumn($pdo, 'deliverables', 'capture_status', "capture_status ENUM('CAPTURED','CAPTURE_UNAVAILABLE','PENDING','FAILED') NOT NULL DEFAULT 'PENDING' AFTER link_verification_summary");
    avEnsureColumn($pdo, 'deliverables', 'capture_reason', "capture_reason VARCHAR(255) NULL AFTER capture_status");
    avEnsureColumn($pdo, 'deliverables', 'retention_status', "retention_status ENUM('RETAINED','REMOVED','UNAVAILABLE','PENDING') NOT NULL DEFAULT 'PENDING' AFTER capture_reason");

    // 2. Normalized link_verifications table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS link_verifications (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            campaign_id INT UNSIGNED NOT NULL,
            deliverable_id INT UNSIGNED NOT NULL,
            creator_id INT UNSIGNED NOT NULL,
            platform VARCHAR(40) NOT NULL,
            submitted_url VARCHAR(500) NOT NULL,
            final_url VARCHAR(500) NULL,
            link_status ENUM('VERIFIED','INVALID_LINK','INACCESSIBLE','PENDING','FAILED') NOT NULL DEFAULT 'PENDING',
            http_status_code SMALLINT UNSIGNED NULL,
            ip_resolved VARCHAR(45) NULL,
            latency_ms INT UNSIGNED NULL,
            verification_source ENUM('AUTO_SUBMIT','MANUAL_RECHECK','CRON_WORKER','SYSTEM_PROBE') NOT NULL DEFAULT 'AUTO_SUBMIT',
            summary VARCHAR(255) NULL,
            error_details TEXT NULL,
            checked_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
            FOREIGN KEY (deliverable_id) REFERENCES deliverables(id) ON DELETE CASCADE,
            FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE CASCADE,
            INDEX idx_lv_deliv (deliverable_id),
            INDEX idx_lv_camp (campaign_id),
            INDEX idx_lv_status (link_status),
            INDEX idx_lv_checked (checked_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "[MIGRATED] Verified table link_verifications\n";

    // 3. Normalized content_snapshots table (stores real Playwright & fallback capture metadata)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS content_snapshots (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            campaign_id INT UNSIGNED NOT NULL,
            deliverable_id INT UNSIGNED NOT NULL,
            creator_id INT UNSIGNED NOT NULL,
            verification_log_id INT UNSIGNED NULL,
            checkpoint_label VARCHAR(80) NOT NULL DEFAULT 'Initial Submission',
            check_number TINYINT UNSIGNED NOT NULL DEFAULT 1,
            capture_source ENUM('PLAYWRIGHT_AUTO','MANUAL_FALLBACK','SYSTEM_PROBE') NOT NULL DEFAULT 'PLAYWRIGHT_AUTO',
            capture_status ENUM('CAPTURED','CAPTURE_UNAVAILABLE','FAILED') NOT NULL DEFAULT 'CAPTURE_UNAVAILABLE',
            failure_reason VARCHAR(255) NULL,
            file_path VARCHAR(255) NULL,
            file_name VARCHAR(160) NULL,
            file_size INT UNSIGNED NULL,
            mime_type VARCHAR(64) NULL,
            event_key VARCHAR(120) NULL,
            page_title VARCHAR(255) NULL,
            final_url VARCHAR(500) NULL,
            http_status_code SMALLINT UNSIGNED NULL,
            captured_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
            FOREIGN KEY (deliverable_id) REFERENCES deliverables(id) ON DELETE CASCADE,
            FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (verification_log_id) REFERENCES verification_logs(id) ON DELETE SET NULL,
            UNIQUE KEY uniq_snapshot_event (deliverable_id, event_key),
            INDEX idx_cs_camp (campaign_id),
            INDEX idx_cs_status (capture_status),
            INDEX idx_cs_captured (captured_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "[MIGRATED] Verified table content_snapshots\n";

    // 4. Normalized verification_jobs table (tracks scheduled & triggered background jobs)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS verification_jobs (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            campaign_id INT UNSIGNED NOT NULL,
            deliverable_id INT UNSIGNED NOT NULL,
            job_type ENUM('INITIAL_VERIFY','RETENTION_RECHECK','SCREENSHOT_CAPTURE') NOT NULL DEFAULT 'INITIAL_VERIFY',
            status ENUM('PENDING','RUNNING','COMPLETED','UNAVAILABLE','FAILED') NOT NULL DEFAULT 'PENDING',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            result_summary VARCHAR(255) NULL,
            scheduled_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            started_at TIMESTAMP NULL,
            completed_at TIMESTAMP NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
            FOREIGN KEY (deliverable_id) REFERENCES deliverables(id) ON DELETE CASCADE,
            INDEX idx_vj_status_sched (status, scheduled_at),
            INDEX idx_vj_deliv (deliverable_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "[MIGRATED] Verified table verification_jobs\n";

    // 5. Safely backfill deliverables & historical verification_logs evidence into new normalized tables
    $delivs = Database::query("SELECT id, campaign_id, creator_id, content_url, platform, status, submitted_at, notes FROM deliverables");
    $bfLinks = 0;
    $bfSnaps = 0;
    foreach ($delivs as $d) {
        $did = (int)$d['id'];
        $cid = (int)$d['campaign_id'];
        $crid = (int)$d['creator_id'];
        $dSt = strtoupper((string)$d['status']);

        $existingLv = Database::fetch("SELECT id FROM link_verifications WHERE deliverable_id = ? LIMIT 1", [$did]);
        if (!$existingLv) {
            $lvSt = match ($dSt) {
                'VERIFIED', 'VERIFYING' => 'VERIFIED',
                'FAILED' => 'FAILED',
                'FLAGGED' => 'INACCESSIBLE',
                default => 'PENDING',
            };
            $httpCode = ($lvSt === 'VERIFIED') ? 200 : null;
            $sum = trim((string)($d['notes'] ?? '')) ?: ($lvSt === 'VERIFIED' ? 'Previously verified via URL accessibility probe.' : 'Awaiting verification probe.');
            Database::execute(
                "INSERT INTO link_verifications (campaign_id, deliverable_id, creator_id, platform, submitted_url, final_url, link_status, http_status_code, verification_source, summary, checked_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'SYSTEM_PROBE', ?, ?)",
                [$cid, $did, $crid, (string)$d['platform'], (string)$d['content_url'], (string)$d['content_url'], $lvSt, $httpCode, substr($sum, 0, 255), $d['submitted_at'] ?: date('Y-m-d H:i:s')]
            );
            $retSt = match ($dSt) {
                'VERIFIED', 'VERIFYING' => 'RETAINED',
                'FAILED' => 'REMOVED',
                'FLAGGED' => 'UNAVAILABLE',
                default => 'PENDING',
            };
            Database::execute(
                "UPDATE deliverables SET link_status = ?, link_http_code = ?, link_last_checked_at = ?, link_verification_summary = ?, retention_status = ? WHERE id = ?",
                [$lvSt, $httpCode, $d['submitted_at'] ?: date('Y-m-d H:i:s'), substr($sum, 0, 255), $retSt, $did]
            );
            $bfLinks++;
        }

        $vLogs = Database::query("SELECT * FROM verification_logs WHERE deliverable_id = ? ORDER BY id ASC", [$did]);
        foreach ($vLogs as $vl) {
            $raw = (string)($vl['raw_headers'] ?? '');
            if ($raw !== '' && preg_match_all('/Evidence-File:\s*([a-zA-Z0-9_.-]+)/i', $raw, $m)) {
                foreach (array_unique($m[1]) as $fname) {
                    $safe = basename($fname);
                    $abs = __DIR__ . '/../uploads/evidence/' . $safe;
                    if (!is_file($abs)) {
                        continue;
                    }
                    $chk = (int)($vl['check_number'] ?? 1);
                    $evtKey = 'legacy_vl_' . (int)$vl['id'] . '_' . substr(md5($safe), 0, 12);
                    $existsSnap = Database::fetch("SELECT id FROM content_snapshots WHERE deliverable_id = ? AND event_key = ? LIMIT 1", [$did, $evtKey]);
                    if (!$existsSnap) {
                        $srcType = ($chk === 99 || str_starts_with($safe, 'ev_')) ? 'MANUAL_FALLBACK' : 'SYSTEM_PROBE';
                        $lbl = $chk === 1 ? 'Hour 1 (Initial)' : ($chk === 2 ? 'Hour 12' : ($chk === 3 ? 'Hour 24' : ($chk === 99 ? 'Manual Evidence' : 'Retention Check #' . $chk)));
                        $info = @getimagesize($abs);
                        Database::execute(
                            "INSERT INTO content_snapshots (campaign_id, deliverable_id, creator_id, verification_log_id, checkpoint_label, check_number, capture_source, capture_status, file_path, file_name, file_size, mime_type, event_key, final_url, http_status_code, captured_at)
                             VALUES (?, ?, ?, ?, ?, ?, ?, 'CAPTURED', ?, ?, ?, ?, ?, ?, ?, ?)",
                            [
                                $cid,
                                $did,
                                $crid,
                                (int)$vl['id'],
                                $lbl,
                                $chk,
                                $srcType,
                                'uploads/evidence/' . $safe,
                                $safe,
                                (int)@filesize($abs),
                                (string)($info['mime'] ?? 'image/png'),
                                $evtKey,
                                (string)$d['content_url'],
                                !empty($vl['http_status_code']) ? (int)$vl['http_status_code'] : null,
                                $vl['executed_at'] ?: ($vl['scheduled_at'] ?: date('Y-m-d H:i:s')),
                            ]
                        );
                        Database::execute(
                            "UPDATE deliverables SET capture_status = 'CAPTURED', capture_reason = 'Verified evidence stored.' WHERE id = ? AND capture_status = 'PENDING'",
                            [$did]
                        );
                        $bfSnaps++;
                    }
                }
            }
        }
    }

    echo "[MIGRATED] Backfilled {$bfLinks} link verification(s) and {$bfSnaps} snapshot record(s).\n";
    echo "[SUCCESS] Auto-verification database schema ready.\n";
} catch (Exception $e) {
    fwrite(STDERR, "[FAIL] Migration error: " . $e->getMessage() . PHP_EOL);
    exit(1);
}
