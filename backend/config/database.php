<?php
/**
 * Database configuration and SQLite schema initialization.
 * Uses PDO with prepared statements, WAL mode, and foreign key enforcement.
 */

declare(strict_types=1);

define('PROJECT_ROOT', realpath(__DIR__ . '/../../'));
define('DB_DIR', PROJECT_ROOT . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'database');
define('DB_PATH', DB_DIR . DIRECTORY_SEPARATOR . 'database.sqlite');

/**
 * Returns a configured PDO instance connected to the SQLite database.
 */
function get_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    if (!is_dir(DB_DIR)) {
        mkdir(DB_DIR, 0775, true);
    }

    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    initialize_schema($pdo);

    return $pdo;
}

/**
 * Creates tables and default settings if they do not exist.
 */
function initialize_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS scans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            company_name TEXT NOT NULL,
            website_url TEXT NOT NULL,
            use_browser INTEGER NOT NULL DEFAULT 0,
            max_pages INTEGER NOT NULL DEFAULT 12,
            status TEXT NOT NULL DEFAULT 'queued',
            links_found INTEGER NOT NULL DEFAULT 0,
            missing_links INTEGER NOT NULL DEFAULT 0,
            unverified_links INTEGER NOT NULL DEFAULT 0,
            csv_path TEXT,
            log_path TEXT,
            stdout_log TEXT,
            stderr_log TEXT,
            error_message TEXT,
            stop_requested INTEGER NOT NULL DEFAULT 0,
            checkpoint_json TEXT,
            worker_token TEXT,
            created_at TEXT NOT NULL,
            started_at TEXT,
            completed_at TEXT
        );

        CREATE INDEX IF NOT EXISTS idx_scans_status ON scans(status);
        CREATE INDEX IF NOT EXISTS idx_scans_created_at ON scans(created_at);
        CREATE INDEX IF NOT EXISTS idx_scans_company ON scans(company_name);

        CREATE TABLE IF NOT EXISTS scan_results (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            scan_id INTEGER NOT NULL,
            company_name TEXT NOT NULL,
            website TEXT NOT NULL,
            date_checked TEXT NOT NULL,
            platform TEXT NOT NULL,
            status TEXT NOT NULL,
            profile_url TEXT,
            found_at TEXT,
            notes TEXT,
            created_at TEXT NOT NULL,
            FOREIGN KEY (scan_id) REFERENCES scans(id) ON DELETE CASCADE,
            UNIQUE (scan_id, platform)
        );

        CREATE INDEX IF NOT EXISTS idx_results_scan_id ON scan_results(scan_id);
        CREATE INDEX IF NOT EXISTS idx_results_platform ON scan_results(platform);
        CREATE INDEX IF NOT EXISTS idx_results_status ON scan_results(status);

        CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        );
    ");

    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $columns = $pdo->query('PRAGMA table_info(scans)')->fetchAll(PDO::FETCH_COLUMN, 1);
        $migrations = [
            'stop_requested' => 'INTEGER NOT NULL DEFAULT 0',
            'checkpoint_json' => 'TEXT',
            'worker_token' => 'TEXT',
        ];
        foreach ($migrations as $column => $definition) {
            if (!in_array($column, $columns, true)) {
                $pdo->exec("ALTER TABLE scans ADD COLUMN {$column} {$definition}");
            }
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }

    $defaults = [
        'default_max_pages' => '12',
        'default_browser_mode' => '0',
        'python_executable' => 'python',
    ];

    $stmt = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (:key, :value)');
    foreach ($defaults as $key => $value) {
        $stmt->execute([':key' => $key, ':value' => $value]);
    }
}
