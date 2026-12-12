<?php
/**
 * GET / POST /backend/api/settings.php
 * Reads and persists dashboard configuration settings in SQLite.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../services/scanner.php';

$pdo = get_db();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $rows = $pdo->query('SELECT key, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    json_response([
        'success' => true,
        'settings' => [
            'default_max_pages' => (int)($rows['default_max_pages'] ?? 12),
            'default_browser_mode' => (int)($rows['default_browser_mode'] ?? 0) === 1,
            'python_executable' => $rows['python_executable'] ?? 'python',
        ],
    ]);
}

if ($method === 'POST') {
    require_csrf_token();
    $body = read_json_body();

    $maxPages = isset($body['default_max_pages']) ? (int)$body['default_max_pages'] : 12;
    if ($maxPages < 1 || $maxPages > 50) {
        json_error('Default max pages must be between 1 and 50.', 422);
    }

    $browserMode = !empty($body['default_browser_mode']) ? '1' : '0';
    $pythonExe = trim((string)($body['python_executable'] ?? 'python'));
    if (!in_array($pythonExe, ALLOWED_PYTHON_BINS, true)) {
        json_error('Python executable must be one of: python, python3, py.', 422);
    }

    $stmt = $pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (:key, :value)');
    $stmt->execute([':key' => 'default_max_pages', ':value' => (string)$maxPages]);
    $stmt->execute([':key' => 'default_browser_mode', ':value' => $browserMode]);
    $stmt->execute([':key' => 'python_executable', ':value' => $pythonExe]);

    json_response([
        'success' => true,
        'settings' => [
            'default_max_pages' => $maxPages,
            'default_browser_mode' => $browserMode === '1',
            'python_executable' => $pythonExe,
        ],
    ]);
}

json_error('Method not allowed.', 405);
