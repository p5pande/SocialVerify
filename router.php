<?php
/**
 * Optional PHP built-in server router for enhanced path protection:
 *   php -S 127.0.0.1:8000 router.php
 */

declare(strict_types=1);

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Block direct HTTP access to internal backend files, SQLite database, and raw directories
$blockedPrefixes = [
    '/backend/config',
    '/backend/database',
    '/backend/services',
    '/backend/worker.php',
    '/01_Screenshots',
    '/02_Results',
    '/03_Reports',
    '/md',
    '/.git',
    '/router.php',
    '/extract_social_links.py',
    '/validate_results.py',
];

foreach ($blockedPrefixes as $prefix) {
    if (stripos($uriPath, $prefix) === 0) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo '403 Forbidden';
        exit;
    }
}

if ($uriPath === '/' || $uriPath === '/index.php') {
    require __DIR__ . '/index.php';
    exit;
}

// Let PHP's built-in server handle existing files under /frontend/ and /backend/api/
return false;
