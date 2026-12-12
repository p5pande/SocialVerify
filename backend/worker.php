<?php
/**
 * Background CLI worker that executes a queued scan job via proc_open().
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

if ($argc < 3 || !ctype_digit((string)$argv[1]) || !preg_match('/^[a-f0-9]{48}$/', (string)$argv[2])) {
    fwrite(STDERR, "Usage: php worker.php <job_id> <worker_token>\n");
    exit(1);
}

$jobId = (int)$argv[1];
$workerToken = (string)$argv[2];

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/services/scanner.php';

$pdo = get_db();
$jobsDir = PROJECT_ROOT . DIRECTORY_SEPARATOR . '02_Results' . DIRECTORY_SEPARATOR . 'jobs';
if (!is_dir($jobsDir) && !mkdir($jobsDir, 0775, true) && !is_dir($jobsDir)) {
    fwrite(STDERR, "Unable to create scan jobs directory.\n");
    exit(1);
}

$lock = fopen(scan_process_lock_path($jobId, 'worker'), 'c+');
if ($lock === false) {
    fwrite(STDERR, "Unable to open scan worker lock.\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fclose($lock);
    fwrite(STDERR, "A worker is already running for this scan.\n");
    exit(1);
}

$exitCode = 0;
try {
    $stmt = $pdo->prepare('SELECT status, worker_token FROM scans WHERE id = :id');
    $stmt->execute([':id' => $jobId]);
    $scan = $stmt->fetch();
    $stmt->closeCursor();

    if ($scan && hash_equals($workerToken, (string)$scan['worker_token'])
        && in_array($scan['status'], ['queued', 'running'], true)) {
        $startedAt = date('Y-m-d H:i:s');
        $update = $pdo->prepare("
            UPDATE scans
            SET status = 'running', started_at = COALESCE(started_at, :started_at)
            WHERE id = :id AND worker_token = :token AND status IN ('queued', 'running')
        ");
        $update->execute([
            ':started_at' => $startedAt,
            ':id' => $jobId,
            ':token' => $workerToken,
        ]);
        if ($update->rowCount() === 1) {
            run_scanner_process($pdo, $jobId);
        }
    }
} catch (Throwable $e) {
    $state = $pdo->prepare('SELECT status, stop_requested FROM scans WHERE id = :id');
    $state->execute([':id' => $jobId]);
    $current = $state->fetch();
    $state->closeCursor();
    if ($current && ($current['status'] === 'stopping' || (int)$current['stop_requested'] === 1)) {
        $scanStmt = $pdo->prepare('SELECT csv_path FROM scans WHERE id = :id');
        $scanStmt->execute([':id' => $jobId]);
        $csvPath = (string)$scanStmt->fetchColumn();
        $scanStmt->closeCursor();
        $absCsvPath = PROJECT_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $csvPath);
        $rows = is_file($absCsvPath) ? parse_scanner_csv($absCsvPath) : [];
        import_scan_results($pdo, $jobId, $rows, '', '', 'stopped');
    } else {
        mark_scan_failed($pdo, $jobId, 'Background worker error: ' . $e->getMessage(), '', '');
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}

exit($exitCode);
