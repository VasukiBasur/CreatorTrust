<?php
/**
 * CreatorTrust — Scheduled Retention Check & Playwright Screenshot Worker
 * Run periodically via Cron / Windows Task Scheduler, or triggered asynchronously by deliverable submission.
 *
 * Usage:
 *   php cli/run_retention_worker.php                     (Process all due pending verification_jobs & scheduled retention checks)
 *   php cli/run_retention_worker.php --force-all         (Execute all pending scheduled checks regardless of timestamp)
 *   php cli/run_retention_worker.php --deliverable-id=12 (Run retention recheck + Playwright capture for deliverable #12)
 *   php cli/run_retention_worker.php --deliverable-id=12 --capture-only  (Execute pending Playwright capture job only)
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Access Denied: CLI execution only.\n");
}

set_time_limit(180);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/ContentVerificationService.php';

$forceAll = in_array('--force-all', $argv, true);
$captureOnly = in_array('--capture-only', $argv, true);
$delivId = null;
$jobId = null;
$argCheckNum = null;
$argLogId = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--deliverable-id=')) {
        $delivId = (int)substr($arg, 17);
    } elseif (str_starts_with($arg, '--job-id=')) {
        $jobId = (int)substr($arg, 9);
    } elseif (str_starts_with($arg, '--check-number=')) {
        $argCheckNum = (int)substr($arg, 15);
    } elseif (str_starts_with($arg, '--log-id=')) {
        $argLogId = (int)substr($arg, 9);
    }
}

echo "[" . date('Y-m-d H:i:s') . "] CreatorTrust Retention & Screenshot Worker starting...\n";

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] MySQL connection unavailable.\n");
    exit(1);
}

// 1. Targeted background Playwright capture mode
if ($captureOnly && $delivId !== null && $delivId > 0) {
    $d = Database::fetch("SELECT * FROM deliverables WHERE id = ? LIMIT 1", [$delivId]);
    if (!$d) {
        echo "[SKIP] Deliverable #{$delivId} not found.\n";
        exit(0);
    }
    if ($argLogId && $argLogId > 0) {
        $vl = Database::fetch("SELECT id, check_number, http_status_code FROM verification_logs WHERE id = ? AND deliverable_id = ? LIMIT 1", [$argLogId, $delivId]);
    } elseif ($argCheckNum !== null && $argCheckNum === 0) {
        $vl = null;
    } elseif ($argCheckNum && $argCheckNum > 0) {
        $vl = Database::fetch("SELECT id, check_number, http_status_code FROM verification_logs WHERE deliverable_id = ? AND check_number = ? ORDER BY id DESC LIMIT 1", [$delivId, $argCheckNum]);
    } else {
        $vl = Database::fetch("SELECT id, check_number, http_status_code FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) ORDER BY check_number ASC, id DESC LIMIT 1", [$delivId]);
    }
    $chk = ($argCheckNum !== null && $argCheckNum >= 0) ? $argCheckNum : (int)($vl['check_number'] ?? 1);
    $vlId = $vl ? (int)$vl['id'] : ($argLogId ?: null);
    $lbl = ContentVerificationService::checkpointLabelForNumber($chk);
    $evtKey = $chk === 0
        ? ('submit_d' . $delivId . '_c0_' . substr(md5((string)($d['content_url'] ?? '')), 0, 10))
        : ('ckpt_d' . $delivId . '_c' . $chk . '_vl' . ($vlId ?: 0));

    if ($jobId) {
        Database::execute("UPDATE verification_jobs SET status = 'RUNNING', attempts = attempts + 1, started_at = NOW() WHERE id = ?", [$jobId]);
    }
    $cap = ContentVerificationService::capturePageScreenshot(
        (int)$d['campaign_id'],
        $delivId,
        (int)$d['creator_id'],
        (string)$d['content_url'],
        $chk,
        $lbl,
        $evtKey,
        $vlId,
        (int)($vl['http_status_code'] ?? 0)
    );
    if (!empty($cap['removed'])) {
        Database::execute("UPDATE deliverables SET link_status = 'FAILED', retention_status = 'REMOVED' WHERE id = ?", [$delivId]);
    }
    if ($jobId) {
        $jSt = ($cap['capture_status'] ?? '') === 'CAPTURED' ? 'COMPLETED' : (($cap['capture_status'] ?? '') === 'CAPTURE_UNAVAILABLE' ? 'UNAVAILABLE' : 'FAILED');
        Database::execute(
            "UPDATE verification_jobs SET status = ?, result_summary = ?, completed_at = NOW() WHERE id = ?",
            [$jSt, substr((string)($cap['reason'] ?? ''), 0, 255), $jobId]
        );
    }
    echo "[CAPTURE] Deliverable #{$delivId} => {$cap['capture_status']} | {$cap['reason']}\n";
    exit(0);
}

// 2. Pending background screenshot jobs in queue
$jobSql = "SELECT * FROM verification_jobs WHERE job_type = 'SCREENSHOT_CAPTURE' AND status = 'PENDING'";
$jobParams = [];
if ($delivId !== null && $delivId > 0) {
    $jobSql .= " AND deliverable_id = ?";
    $jobParams[] = $delivId;
}
$jobSql .= " ORDER BY id ASC LIMIT 20";
$pendingJobs = Database::query($jobSql, $jobParams);
foreach ($pendingJobs as $pj) {
    $did = (int)$pj['deliverable_id'];
    $d = Database::fetch("SELECT * FROM deliverables WHERE id = ? LIMIT 1", [$did]);
    if (!$d) {
        Database::execute("UPDATE verification_jobs SET status = 'FAILED', result_summary = 'Deliverable missing', completed_at = NOW() WHERE id = ?", [(int)$pj['id']]);
        continue;
    }
    Database::execute("UPDATE verification_jobs SET status = 'RUNNING', attempts = attempts + 1, started_at = NOW() WHERE id = ?", [(int)$pj['id']]);
    $hasApprovedCheck = strtoupper((string)($d['brand_review_status'] ?? 'PENDING')) === 'APPROVED';
    $vl = $hasApprovedCheck
        ? Database::fetch("SELECT id, check_number, http_status_code FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) ORDER BY (status = 'PENDING') DESC, check_number ASC, id DESC LIMIT 1", [$did])
        : null;
    $chk = $vl ? (int)$vl['check_number'] : 0;
    $lbl = ContentVerificationService::checkpointLabelForNumber($chk);
    $evtKey = $chk === 0
        ? ('submit_d' . $did . '_c0_' . substr(md5((string)($d['content_url'] ?? '')), 0, 10))
        : ('job_' . (int)$pj['id']);
    $cap = ContentVerificationService::capturePageScreenshot(
        (int)$d['campaign_id'],
        $did,
        (int)$d['creator_id'],
        (string)$d['content_url'],
        $chk,
        $lbl,
        $evtKey,
        $vl ? (int)$vl['id'] : null,
        (int)($vl['http_status_code'] ?? 0)
    );
    $jSt = ($cap['capture_status'] ?? '') === 'CAPTURED' ? 'COMPLETED' : 'UNAVAILABLE';
    Database::execute("UPDATE verification_jobs SET status = ?, result_summary = ?, completed_at = NOW() WHERE id = ?", [$jSt, substr((string)($cap['reason'] ?? ''), 0, 255), (int)$pj['id']]);
    echo "[JOB #{$pj['id']}] Deliverable #{$did} => {$cap['capture_status']} ({$cap['reason']})\n";
}

// 3. Targeted full retention recheck (sync link + Playwright screenshot) OR scheduled due checks
if ($delivId !== null && $delivId > 0 && !$forceAll) {
    $res = ContentVerificationService::runRetentionRecheck($delivId, 0, 'CRON_WORKER', true);
    echo "[RECHECK] Deliverable #{$delivId}: Link={$res['link_status']}, Capture={$res['capture_status']}, Retention={$res['retention_status']} ({$res['summary']})\n";
    exit(0);
}

$stats = ContentVerificationService::runScheduledWorker($forceAll, $delivId);
echo "[DONE] Processed={$stats['processed']} | Captured={$stats['captured']} | Unavailable={$stats['unavailable']} | Removed/Failed={$stats['failed']}\n";
foreach ($stats['details'] as $dt) {
    echo "  - Deliverable #{$dt['deliverable_id']}: Link={$dt['link_status']} | Capture={$dt['capture_status']} | Retention={$dt['retention_status']} | {$dt['summary']}\n";
}
exit(0);
