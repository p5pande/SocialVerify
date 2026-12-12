<?php
/**
 * Background CLI worker that executes a queued scan job via proc_open().
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

if ($argc < 2 || !ctype_digit((string)$argv[1])) {
    fwrite(STDERR, "Usage: php worker.php <job_id>\n");
    exit(1);
}

$jobId = (int)$argv[1];

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/services/scanner.php';

$pdo = get_db();
run_scanner_process($pdo, $jobId);
