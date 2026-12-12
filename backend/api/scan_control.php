<?php
/**
 * POST /backend/api/scan_control.php - Pause, resume, or stop one scan.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../services/scanner.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed.', 405);
}

require_csrf_token();
$body = read_json_body();
$jobId = (int)($body['id'] ?? 0);
$action = trim((string)($body['action'] ?? ''));
if ($jobId <= 0) {
    json_error('Valid scan ID is required.', 400);
}
if (!in_array($action, ['pause', 'resume', 'stop'], true)) {
    json_error('A valid scan action is required.', 400);
}

$pdo = get_db();
$scan = refresh_scan_process_state($pdo, $jobId);
if (!$scan) {
    json_error('Scan record not found.', 404);
}

if ($action === 'pause') {
    if ($scan['status'] !== 'running') {
        json_error('Only a running scan can be paused.', 409);
    }

    $stmt = $pdo->prepare("
        UPDATE scans SET status = 'pausing'
        WHERE id = :id AND status = 'running' AND stop_requested = 0
    ");
    $stmt->execute([':id' => $jobId]);
    if ($stmt->rowCount() !== 1) {
        json_error('The scan state changed before it could be paused.', 409);
    }
    json_response(['success' => true, 'scan' => ['id' => $jobId, 'status' => 'pausing']], 202);
}

if ($action === 'resume') {
    if ($scan['status'] !== 'paused') {
        json_error('Only a paused scan can be resumed.', 409);
    }
    if (!scan_process_is_active($jobId, 'worker') || !scan_process_is_active($jobId, 'python')) {
        refresh_scan_process_state($pdo, $jobId);
        json_error('The paused worker cannot be recovered; the scan was not resumed.', 409);
    }

    $stmt = $pdo->prepare("
        UPDATE scans SET status = 'running'
        WHERE id = :id AND status = 'paused' AND stop_requested = 0
    ");
    $stmt->execute([':id' => $jobId]);
    if ($stmt->rowCount() !== 1) {
        json_error('The scan state changed before it could be resumed.', 409);
    }
    json_response(['success' => true, 'scan' => ['id' => $jobId, 'status' => 'running']]);
}

if (!in_array($scan['status'], ['queued', 'running', 'pausing', 'paused'], true)) {
    json_error('Only an active scan can be stopped.', 409);
}

$stmt = $pdo->prepare("
    UPDATE scans SET status = 'stopping', stop_requested = 1
    WHERE id = :id AND status = :status AND stop_requested = 0
");
$stmt->execute([':id' => $jobId, ':status' => $scan['status']]);
if ($stmt->rowCount() !== 1) {
    json_error('The scan state changed before it could be stopped.', 409);
}

$deadline = microtime(true) + 5;
do {
    if (!scan_process_is_active($jobId, 'worker') && !scan_process_is_active($jobId, 'python')) {
        $scan = refresh_scan_process_state($pdo, $jobId);
        break;
    }
    usleep(100000);
} while (microtime(true) < $deadline);

$stmt = $pdo->prepare('SELECT status FROM scans WHERE id = :id');
$stmt->execute([':id' => $jobId]);
$status = $stmt->fetchColumn();
if ($status === 'stopping') {
    json_response([
        'success' => true,
        'scan' => ['id' => $jobId, 'status' => 'stopping'],
        'message' => 'Stop requested; waiting for the current operation to finish.',
    ], 202);
}

json_response(['success' => true, 'scan' => ['id' => $jobId, 'status' => $status]]);
