<?php
/**
 * POST /backend/api/start_scan.php
 * Validates input, prevents duplicate concurrent scans, creates a job,
 * and launches the background Python scanner worker.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../services/scanner.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed.', 405);
}

require_csrf_token();

$input = read_json_body();
if (empty($input) && !empty($_POST)) {
    $input = $_POST;
}

[$companyName, $websiteUrl, $useBrowser, $maxPages] = validate_scan_input($input);

$pdo = get_db();

$active = find_active_scan($pdo, $companyName, $websiteUrl);
if ($active !== null) {
    json_error(
        sprintf('A scan for "%s" (%s) is already %s (Job #%d).', $active['company_name'], $active['website_url'], $active['status'], $active['id']),
        409,
        ['existing_job_id' => (int)$active['id']]
    );
}

$jobId = create_scan_job($pdo, $companyName, $websiteUrl, $useBrowser, $maxPages);

if (!launch_background_worker($pdo, $jobId)) {
    mark_scan_failed($pdo, $jobId, 'Failed to launch background scan worker.', '', '');
    json_error('Failed to launch background scan worker.', 500, ['job_id' => $jobId]);
}

json_response([
    'success' => true,
    'job_id' => $jobId,
    'status' => 'queued',
    'company_name' => $companyName,
    'website_url' => $websiteUrl,
], 202);
