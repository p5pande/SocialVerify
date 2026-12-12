<?php
/**
 * GET /backend/api/scan_status.php?id=<job_id>
 * Returns current job status, timestamps, live log lines, and results when finished.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed.', 405);
}

$jobId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($jobId <= 0) {
    json_error('Valid scan id is required.', 400);
}

$pdo = get_db();
$stmt = $pdo->prepare('SELECT * FROM scans WHERE id = :id');
$stmt->execute([':id' => $jobId]);
$scan = $stmt->fetch();

if (!$scan) {
    json_error('Scan job not found.', 404);
}

$liveLog = '';
if (!empty($scan['log_path'])) {
    $absLog = realpath(PROJECT_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $scan['log_path']));
    $jobsRoot = realpath(PROJECT_ROOT . DIRECTORY_SEPARATOR . '02_Results' . DIRECTORY_SEPARATOR . 'jobs');
    $jobsRootPrefix = $jobsRoot ? rtrim($jobsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';
    if ($absLog && $jobsRootPrefix !== '' && strpos($absLog, $jobsRootPrefix) === 0 && is_file($absLog)) {
        $liveLog = file_get_contents($absLog) ?: '';
    }
}

$resStmt = $pdo->prepare('SELECT * FROM scan_results WHERE scan_id = :id ORDER BY id ASC');
$resStmt->execute([':id' => $jobId]);
$results = $resStmt->fetchAll();

json_response([
    'success' => true,
    'scan' => [
        'id' => (int)$scan['id'],
        'company_name' => $scan['company_name'],
        'website_url' => $scan['website_url'],
        'use_browser' => (int)$scan['use_browser'],
        'max_pages' => (int)$scan['max_pages'],
        'status' => $scan['status'],
        'links_found' => (int)$scan['links_found'],
        'missing_links' => (int)$scan['missing_links'],
        'unverified_links' => (int)$scan['unverified_links'],
        'error_message' => $scan['error_message'],
        'created_at' => $scan['created_at'],
        'started_at' => $scan['started_at'],
        'completed_at' => $scan['completed_at'],
        'live_log' => $liveLog,
        'stdout_log' => $scan['stdout_log'],
        'stderr_log' => $scan['stderr_log'],
    ],
    'results' => $results,
]);
