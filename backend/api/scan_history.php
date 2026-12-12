<?php
/**
 * GET /backend/api/scan_history.php - Fetch filtered, sorted, paginated scan history.
 * DELETE /backend/api/scan_history.php - Delete a scan record and its results (CSRF protected).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';

$pdo = get_db();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $search = trim((string)($_GET['search'] ?? ''));
    $status = trim((string)($_GET['status'] ?? ''));
    $dateFrom = trim((string)($_GET['date_from'] ?? ''));
    $dateTo = trim((string)($_GET['date_to'] ?? ''));

    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = (int)($_GET['per_page'] ?? 10);
    if (!in_array($perPage, [10, 25, 50], true)) {
        $perPage = 10;
    }

    $allowedSortCols = [
        'id' => 'id',
        'created_at' => 'created_at',
        'company_name' => 'LOWER(company_name)',
        'status' => 'status',
        'links_found' => 'links_found',
    ];
    $sortByKey = trim((string)($_GET['sort_by'] ?? 'id'));
    $sortCol = $allowedSortCols[$sortByKey] ?? 'id';
    $sortDir = strtolower(trim((string)($_GET['sort_dir'] ?? 'desc'))) === 'asc' ? 'ASC' : 'DESC';

    $where = [];
    $params = [];

    if ($search !== '') {
        $where[] = '(LOWER(company_name) LIKE LOWER(:search) OR LOWER(website_url) LIKE LOWER(:search))';
        $params[':search'] = '%' . $search . '%';
    }

    if ($status !== '' && in_array($status, ['queued', 'running', 'completed', 'failed'], true)) {
        $where[] = 'status = :status';
        $params[':status'] = $status;
    }

    if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $where[] = 'date(created_at) >= :date_from';
        $params[':date_from'] = $dateFrom;
    }

    if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $where[] = 'date(created_at) <= :date_to';
        $params[':date_to'] = $dateTo;
    }

    $whereSql = !empty($where) ? (' WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM scans{$whereSql}");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $sql = "SELECT id, company_name, website_url, use_browser, max_pages, status,
                   links_found, missing_links, unverified_links, error_message,
                   created_at, started_at, completed_at
            FROM scans{$whereSql}
            ORDER BY {$sortCol} {$sortDir}, id DESC
            LIMIT :limit OFFSET :offset";

    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $scans = $stmt->fetchAll();

    json_response([
        'success' => true,
        'scans' => $scans,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages,
        ],
    ]);
}

if ($method === 'DELETE' || $method === 'POST') {
    require_csrf_token();

    $body = read_json_body();
    $jobId = isset($_GET['id']) ? (int)$_GET['id'] : (int)($body['id'] ?? 0);
    if ($jobId <= 0) {
        json_error('Valid scan ID is required for deletion.', 400);
    }

    $stmt = $pdo->prepare('SELECT id, status, csv_path, log_path FROM scans WHERE id = :id');
    $stmt->execute([':id' => $jobId]);
    $scan = $stmt->fetch();

    if (!$scan) {
        json_error('Scan record not found.', 404);
    }

    if (in_array($scan['status'], ['queued', 'running'], true)) {
        json_error('Cannot delete an active scan while it is running.', 409);
    }

    $del = $pdo->prepare('DELETE FROM scans WHERE id = :id');
    $del->execute([':id' => $jobId]);

    $jobsRoot = realpath(PROJECT_ROOT . DIRECTORY_SEPARATOR . '02_Results' . DIRECTORY_SEPARATOR . 'jobs');
    if ($jobsRoot) {
        foreach (['csv_path', 'log_path'] as $col) {
            if (!empty($scan[$col])) {
                $target = realpath(PROJECT_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $scan[$col]));
                $jobsRootPrefix = rtrim($jobsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                if ($target && strpos($target, $jobsRootPrefix) === 0 && is_file($target)) {
                    @unlink($target);
                }
            }
        }
    }

    json_response([
        'success' => true,
        'deleted_id' => $jobId,
    ]);
}

json_error('Method not allowed.', 405);
