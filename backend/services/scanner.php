<?php
/**
 * Scanner service: input validation, duplicate prevention, background worker
 * spawning, proc_open() Python execution, and CSV result ingestion.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';

const ALLOWED_PLATFORMS = ['YouTube', 'Instagram', 'Facebook', 'LinkedIn', 'X', 'Threads'];
const ALLOWED_PYTHON_BINS = ['python', 'python3', 'py'];

/**
 * Validates and normalizes scan parameters.
 * Returns [companyName, websiteUrl, useBrowser, maxPages].
 */
function validate_scan_input(array $input): array
{
    $companyName = trim((string)($input['company_name'] ?? ''));
    $websiteUrl = trim((string)($input['website_url'] ?? ''));
    $useBrowser = !empty($input['use_browser']) ? 1 : 0;
    $maxPages = isset($input['max_pages']) ? (int)$input['max_pages'] : 12;

    if ($companyName === '' || mb_strlen($companyName) > 150) {
        json_error('Company Name is required and must be 150 characters or fewer.', 422);
    }

    if (preg_match('/[\x00-\x1F\x7F]/', $companyName)) {
        json_error('Company Name contains invalid control characters.', 422);
    }

    $validUrl = validate_http_url($websiteUrl);
    if ($validUrl === null) {
        json_error('Please enter a valid HTTP or HTTPS website URL (e.g., https://company.com).', 422);
    }

    if ($maxPages < 1 || $maxPages > 50) {
        json_error('Maximum pages must be between 1 and 50.', 422);
    }

    return [$companyName, $validUrl, $useBrowser, $maxPages];
}

/**
 * Checks if an active scan already exists for the same company or URL.
 */
function find_active_scan(PDO $pdo, string $companyName, string $websiteUrl): ?array
{
    $stmt = $pdo->prepare("
        SELECT id, company_name, website_url, status
        FROM scans
        WHERE status IN ('queued', 'running', 'pausing', 'paused', 'stopping')
          AND (LOWER(company_name) = LOWER(:company) OR LOWER(website_url) = LOWER(:url))
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([
        ':company' => $companyName,
        ':url' => $websiteUrl,
    ]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Creates a new scan job record in SQLite and returns its ID.
 */
function create_scan_job(PDO $pdo, string $companyName, string $websiteUrl, int $useBrowser, int $maxPages): int
{
    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("
        INSERT INTO scans (company_name, website_url, use_browser, max_pages, status, created_at)
        VALUES (:company, :url, :browser, :max_pages, 'queued', :created_at)
    ");
    $stmt->execute([
        ':company' => $companyName,
        ':url' => $websiteUrl,
        ':browser' => $useBrowser,
        ':max_pages' => $maxPages,
        ':created_at' => $now,
    ]);
    $jobId = (int)$pdo->lastInsertId();

    $relCsv = '02_Results/jobs/scan_' . $jobId . '.csv';
    $relLog = '02_Results/jobs/scan_' . $jobId . '.log';
    $update = $pdo->prepare('UPDATE scans SET csv_path = :csv, log_path = :log WHERE id = :id');
    $update->execute([
        ':csv' => $relCsv,
        ':log' => $relLog,
        ':id' => $jobId,
    ]);

    return $jobId;
}

function resolve_scan_job_file(string $relativePath): ?string
{
    $jobsRoot = realpath(PROJECT_ROOT . DIRECTORY_SEPARATOR . '02_Results' . DIRECTORY_SEPARATOR . 'jobs');
    if (!$jobsRoot) {
        return null;
    }

    $target = realpath(PROJECT_ROOT . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));
    $jobsRootPrefix = rtrim($jobsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    return $target && strpos($target, $jobsRootPrefix) === 0 && is_file($target) ? $target : null;
}

function refresh_scan_process_state(PDO $pdo, int $jobId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM scans WHERE id = :id');
    $stmt->execute([':id' => $jobId]);
    $scan = $stmt->fetch();
    $stmt->closeCursor();
    if (!$scan) {
        return null;
    }

    $workerActive = scan_process_is_active($jobId, 'worker');
    $pythonActive = scan_process_is_active($jobId, 'python');
    $createdAt = strtotime((string)$scan['created_at']);
    $queuedWorkerExpired = $createdAt === false || time() - $createdAt >= 15;

    if ($scan['status'] === 'stopping' && !$workerActive && !$pythonActive) {
        $csvPath = resolve_scan_job_file((string)($scan['csv_path'] ?? ''));
        $rows = $csvPath ? parse_scanner_csv($csvPath) : [];
        import_scan_results($pdo, $jobId, $rows, (string)($scan['stdout_log'] ?? ''), (string)($scan['stderr_log'] ?? ''), 'stopped');
    } elseif ($scan['status'] === 'queued' && !$workerActive && !$pythonActive && $queuedWorkerExpired) {
        mark_scan_failed(
            $pdo,
            $jobId,
            'The queued scan worker is no longer available; the scan was not started.',
            (string)($scan['stdout_log'] ?? ''),
            (string)($scan['stderr_log'] ?? '')
        );
    } elseif (in_array($scan['status'], ['running', 'pausing', 'paused'], true) && !$workerActive) {
        mark_scan_failed(
            $pdo,
            $jobId,
            'The scan worker is no longer available. Its last completed checkpoint was retained; the scan was not resumed.',
            (string)($scan['stdout_log'] ?? ''),
            (string)($scan['stderr_log'] ?? '')
        );
    }

    $stmt->execute([':id' => $jobId]);
    $scan = $stmt->fetch();
    $stmt->closeCursor();
    return $scan ?: null;
}

/**
 * Launches backend/worker.php asynchronously so the HTTP request returns immediately.
 */
function scan_process_lock_path(int $jobId, string $process): string
{
    if (!in_array($process, ['worker', 'python'], true)) {
        throw new InvalidArgumentException('Invalid scan process type.');
    }

    return PROJECT_ROOT . DIRECTORY_SEPARATOR . '02_Results' . DIRECTORY_SEPARATOR . 'jobs'
        . DIRECTORY_SEPARATOR . 'scan_' . $jobId . '.' . $process . '.lock';
}

function scan_process_is_active(int $jobId, string $process): bool
{
    $path = scan_process_lock_path($jobId, $process);
    if (!is_file($path)) {
        return false;
    }

    $handle = fopen($path, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Unable to inspect scan process lock.');
    }

    $locked = flock($handle, LOCK_EX | LOCK_NB);
    if ($locked) {
        flock($handle, LOCK_UN);
    }
    fclose($handle);

    return !$locked;
}

function launch_background_worker(PDO $pdo, int $jobId): bool
{
    $workerScript = PROJECT_ROOT . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'worker.php';
    if (!is_file($workerScript)) {
        return false;
    }

    $jobsDir = PROJECT_ROOT . DIRECTORY_SEPARATOR . '02_Results' . DIRECTORY_SEPARATOR . 'jobs';
    if (!is_dir($jobsDir)) {
        if (!mkdir($jobsDir, 0775, true) && !is_dir($jobsDir)) {
            return false;
        }
    }

    $workerToken = bin2hex(random_bytes(24));
    $tokenStmt = $pdo->prepare("
        UPDATE scans SET worker_token = :token
        WHERE id = :id AND status IN ('queued', 'running') AND stop_requested = 0
    ");
    $tokenStmt->execute([':token' => $workerToken, ':id' => $jobId]);
    if ($tokenStmt->rowCount() !== 1) {
        return false;
    }

    $phpBin = PHP_BINARY ?: 'php';

    if (PHP_OS_FAMILY === 'Windows') {
        $cmd = 'start "" /B ' . escapeshellarg($phpBin) . ' ' . escapeshellarg($workerScript)
            . ' ' . $jobId . ' ' . escapeshellarg($workerToken) . ' > NUL 2>&1';
        $handle = popen($cmd, 'r');
        if ($handle === false) {
            $pdo->prepare('UPDATE scans SET worker_token = NULL WHERE id = :id AND worker_token = :token')
                ->execute([':id' => $jobId, ':token' => $workerToken]);
            return false;
        }
        pclose($handle);
    } else {
        $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($workerScript) . ' ' . $jobId . ' '
            . escapeshellarg($workerToken) . ' > /dev/null 2>&1 &';
        exec($cmd, $output, $code);
        if ($code !== 0) {
            $pdo->prepare('UPDATE scans SET worker_token = NULL WHERE id = :id AND worker_token = :token')
                ->execute([':id' => $jobId, ':token' => $workerToken]);
            return false;
        }
    }

    $deadline = microtime(true) + 5;
    do {
        if (scan_process_is_active($jobId, 'worker')) {
            return true;
        }
        usleep(100000);
    } while (microtime(true) < $deadline);

    $pdo->prepare('UPDATE scans SET worker_token = NULL WHERE id = :id AND worker_token = :token')
        ->execute([':id' => $jobId, ':token' => $workerToken]);
    return false;
}

/**
 * Resolves the configured Python executable safely.
 */
function get_safe_python_executable(PDO $pdo): string
{
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE key = 'python_executable'");
    $stmt->execute();
    $val = trim((string)$stmt->fetchColumn());
    if (in_array($val, ALLOWED_PYTHON_BINS, true)) {
        return $val;
    }
    return 'python';
}

/**
 * Executes extract_social_links.py via proc_open() and imports the resulting CSV into SQLite.
 */
function run_scanner_process(PDO $pdo, int $jobId): void
{
    $stmt = $pdo->prepare('SELECT * FROM scans WHERE id = :id');
    $stmt->execute([':id' => $jobId]);
    $scan = $stmt->fetch();
    $stmt->closeCursor();

    if (!$scan) {
        return;
    }

    $scriptPath = PROJECT_ROOT . DIRECTORY_SEPARATOR . 'extract_social_links.py';
    if (!is_file($scriptPath)) {
        mark_scan_failed($pdo, $jobId, 'extract_social_links.py was not found in project root.', '', '');
        return;
    }

    $relCsvPath = $scan['csv_path'] ?: ('02_Results/jobs/scan_' . $jobId . '.csv');
    $relLogPath = $scan['log_path'] ?: ('02_Results/jobs/scan_' . $jobId . '.log');
    $absCsvPath = PROJECT_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relCsvPath);

    $jobsDir = dirname($absCsvPath);
    if (!is_dir($jobsDir)) {
        mkdir($jobsDir, 0775, true);
    }

    $pythonExe = get_safe_python_executable($pdo);

    $cmdParts = [
        escapeshellarg($pythonExe),
        escapeshellarg($scriptPath),
        '--name',
        escapeshellarg($scan['company_name']),
        '--url',
        escapeshellarg($scan['website_url']),
    ];

    if ((int)$scan['use_browser'] === 1) {
        $cmdParts[] = '--browser';
    }

    $cmdParts[] = '--max-pages';
    $cmdParts[] = (string)(int)$scan['max_pages'];
    $cmdParts[] = '--out';
    $cmdParts[] = escapeshellarg($relCsvPath);
    $cmdParts[] = '--log';
    $cmdParts[] = escapeshellarg($relLogPath);
    $cmdParts[] = '--scan-id';
    $cmdParts[] = (string)$jobId;
    $cmdParts[] = '--database';
    $cmdParts[] = escapeshellarg(DB_PATH);
    $cmdParts[] = '--python-lock';
    $cmdParts[] = escapeshellarg(scan_process_lock_path($jobId, 'python'));

    $command = implode(' ', $cmdParts);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open($command, $descriptors, $pipes, PROJECT_ROOT);
    if (!is_resource($process)) {
        mark_scan_failed($pdo, $jobId, 'Failed to start Python subprocess via proc_open().', '', '');
        return;
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    $stateStmt = $pdo->prepare('SELECT status, stop_requested FROM scans WHERE id = :id');
    $stateStmt->execute([':id' => $jobId]);
    $latestState = $stateStmt->fetch();
    $stateStmt->closeCursor();
    if ($latestState && ($latestState['status'] === 'stopping' || (int)$latestState['stop_requested'] === 1)) {
        $rows = is_file($absCsvPath) ? parse_scanner_csv($absCsvPath) : [];
        import_scan_results($pdo, $jobId, $rows, $stdout, $stderr, 'stopped');
        return;
    }

    if ($exitCode !== 0) {
        $errMsg = trim($stderr) !== '' ? trim($stderr) : (trim($stdout) !== '' ? trim($stdout) : "Python exited with code {$exitCode}");
        mark_scan_failed($pdo, $jobId, $errMsg, $stdout, $stderr, $scan);
        return;
    }

    if (!is_file($absCsvPath)) {
        mark_scan_failed($pdo, $jobId, 'Python completed but output CSV was not generated.', $stdout, $stderr, $scan);
        return;
    }

    $rows = parse_scanner_csv($absCsvPath);
    if (empty($rows)) {
        mark_scan_failed($pdo, $jobId, 'Output CSV was empty or could not be parsed.', $stdout, $stderr, $scan);
        return;
    }

    import_scan_results($pdo, $jobId, $rows, $stdout, $stderr);
}

/**
 * Parses the UTF-8 (with optional BOM) CSV produced by extract_social_links.py.
 */
function parse_scanner_csv(string $filePath): array
{
    $handle = fopen($filePath, 'rb');
    if ($handle === false) {
        return [];
    }

    // Strip UTF-8 BOM if present
    $bom = fread($handle, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($handle);
    }

    $headers = fgetcsv($handle);
    if (!$headers || !is_array($headers)) {
        fclose($handle);
        return [];
    }

    $headers = array_map(static fn($h) => trim((string)$h), $headers);
    $rows = [];
    while (($data = fgetcsv($handle)) !== false) {
        if (count($data) < count($headers)) {
            continue;
        }
        $assoc = [];
        foreach ($headers as $idx => $col) {
            $assoc[$col] = isset($data[$idx]) ? trim((string)$data[$idx]) : '';
        }
        $rows[] = $assoc;
    }
    fclose($handle);

    return $rows;
}

/**
 * Stores parsed CSV rows into scan_results without duplicating records, and updates scan summary.
 */
function import_scan_results(PDO $pdo, int $jobId, array $rows, string $stdout, string $stderr, ?string $statusOverride = null): void
{
    $linksFound = 0;
    $missingLinks = 0;
    $unverifiedLinks = 0;
    $unavailableCount = 0;
    $now = date('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $insertStmt = $pdo->prepare("
            INSERT OR REPLACE INTO scan_results
                (scan_id, company_name, website, date_checked, platform, status, profile_url, found_at, notes, created_at)
            VALUES
                (:scan_id, :company_name, :website, :date_checked, :platform, :status, :profile_url, :found_at, :notes, :created_at)
        ");

        foreach ($rows as $row) {
            $platform = $row['Platform'] ?? '';
            if (!in_array($platform, ALLOWED_PLATFORMS, true)) {
                continue;
            }
            $status = $row['Status'] ?? 'Unverified';
            if ($status === 'Found') {
                $linksFound++;
            } elseif ($status === 'Not Found') {
                $missingLinks++;
            } elseif ($status === 'Website Unavailable') {
                $missingLinks++;
                $unavailableCount++;
            } else {
                $unverifiedLinks++;
            }

            $insertStmt->execute([
                ':scan_id' => $jobId,
                ':company_name' => $row['Company Name'] ?? '',
                ':website' => $row['Website'] ?? '',
                ':date_checked' => $row['Date Checked'] ?? date('Y-m-d'),
                ':platform' => $platform,
                ':status' => $status,
                ':profile_url' => $row['Profile URL'] ?? '',
                ':found_at' => $row['Found At'] ?? '',
                ':notes' => $row['Notes'] ?? '',
                ':created_at' => $now,
            ]);
        }

        $allUnavailable = ($unavailableCount > 0 && $unavailableCount === count($rows));
        $homepageFetchFailed = (
            preg_match('/\[SUMMARY\]\s+scanned_pages=1\b/', $stdout)
            && preg_match('/\[WARN\s*\].*\[SCAN\]\s+(Could not scan\s+.+)/i', $stdout, $warnMatch)
        );

        $finalStatus = $statusOverride ?? (($allUnavailable || $homepageFetchFailed) ? 'failed' : 'completed');
        $errorMessage = $statusOverride === 'stopped' ? 'Scan stopped by user.' : null;
        if ($statusOverride === null) {
            if ($allUnavailable) {
                $firstReason = trim((string)($rows[0]['Notes'] ?? ''));
                $errorMessage = $firstReason !== ''
                    ? "Website unavailable: {$firstReason}"
                    : 'Website unavailable: no pages could be retrieved from the target URL.';
            } elseif ($homepageFetchFailed) {
                $errorMessage = trim($warnMatch[1]);
                $pdo->prepare("UPDATE scan_results SET status = 'Website Unavailable', notes = :notes WHERE scan_id = :scan_id")
                    ->execute([':notes' => $errorMessage, ':scan_id' => $jobId]);
            }
        }

        $updateStmt = $pdo->prepare("
            UPDATE scans
            SET status = :status,
                links_found = :links_found,
                missing_links = :missing_links,
                unverified_links = :unverified_links,
                stdout_log = :stdout,
                stderr_log = :stderr,
                error_message = :error_message,
                completed_at = :completed_at,
                stop_requested = 0,
                worker_token = NULL
            WHERE id = :id
        ");
        $updateStmt->execute([
            ':status' => $finalStatus,
            ':links_found' => $linksFound,
            ':missing_links' => $missingLinks,
            ':unverified_links' => $unverifiedLinks,
            ':stdout' => $stdout,
            ':stderr' => $stderr,
            ':error_message' => $errorMessage,
            ':completed_at' => $now,
            ':id' => $jobId,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        $importError = 'Database import failed at line ' . $e->getLine() . ': ' . $e->getMessage();
        $stderr .= "\n" . $importError;
        fwrite(STDERR, $importError . PHP_EOL);
        mark_scan_failed($pdo, $jobId, 'Database import failed: ' . $e->getMessage(), $stdout, $stderr);
    }
}

/**
 * Marks a scan job as failed and optionally records Failed platform rows so results remain consistent.
 */
function mark_scan_failed(PDO $pdo, int $jobId, string $errorMessage, string $stdout, string $stderr, ?array $scan = null): void
{
    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("
        UPDATE scans
        SET status = 'failed',
            error_message = :error_message,
            stdout_log = :stdout,
            stderr_log = :stderr,
            completed_at = :completed_at,
            stop_requested = 0,
            worker_token = NULL
        WHERE id = :id
    ");
    $stmt->execute([
        ':error_message' => $errorMessage,
        ':stdout' => $stdout,
        ':stderr' => $stderr,
        ':completed_at' => $now,
        ':id' => $jobId,
    ]);

    if ($scan !== null) {
        $insertStmt = $pdo->prepare("
            INSERT OR IGNORE INTO scan_results
                (scan_id, company_name, website, date_checked, platform, status, profile_url, found_at, notes, created_at)
            VALUES
                (:scan_id, :company_name, :website, :date_checked, :platform, 'Failed', '', '', :notes, :created_at)
        ");
        foreach (ALLOWED_PLATFORMS as $platform) {
            $insertStmt->execute([
                ':scan_id' => $jobId,
                ':company_name' => $scan['company_name'],
                ':website' => $scan['website_url'],
                ':date_checked' => date('Y-m-d'),
                ':platform' => $platform,
                ':notes' => $errorMessage,
                ':created_at' => $now,
            ]);
        }
    }
}
