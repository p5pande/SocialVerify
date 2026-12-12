<?php
/**
 * GET /backend/api/results.php
 * Fetches social link verification results with filtering, sorting, and server-side pagination.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../services/scanner.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed.', 405);
}

$pdo = get_db();

$scanId = isset($_GET['scan_id']) && $_GET['scan_id'] !== '' ? (int)$_GET['scan_id'] : null;
$company = trim((string)($_GET['company'] ?? ''));
$platform = trim((string)($_GET['platform'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));
$search = trim((string)($_GET['search'] ?? ''));

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = (int)($_GET['per_page'] ?? 25);
if (!in_array($perPage, [10, 25, 50], true)) {
    $perPage = 25;
}

$allowedSortCols = [
    'id' => 'r.id',
    'company_name' => 'LOWER(r.company_name)',
    'platform' => 'r.platform',
    'status' => 'r.status',
];
$sortByKey = trim((string)($_GET['sort_by'] ?? 'id'));
$sortCol = $allowedSortCols[$sortByKey] ?? 'r.id';
$sortDir = strtolower(trim((string)($_GET['sort_dir'] ?? 'desc'))) === 'asc' ? 'ASC' : 'DESC';

$where = [];
$params = [];

if ($scanId !== null && $scanId > 0) {
    $where[] = 'r.scan_id = :scan_id';
    $params[':scan_id'] = $scanId;
}

if ($company !== '') {
    $where[] = 'LOWER(r.company_name) = LOWER(:company)';
    $params[':company'] = $company;
}

if ($platform !== '' && in_array($platform, ALLOWED_PLATFORMS, true)) {
    $where[] = 'r.platform = :platform';
    $params[':platform'] = $platform;
}

$allowedStatuses = ['Found', 'Not Found', 'Unverified', 'Website Unavailable', 'Failed'];
if ($status !== '' && in_array($status, $allowedStatuses, true)) {
    $where[] = 'r.status = :status';
    $params[':status'] = $status;
}

if ($search !== '') {
    $where[] = '(LOWER(r.company_name) LIKE LOWER(:search) OR LOWER(r.platform) LIKE LOWER(:search) OR LOWER(r.website) LIKE LOWER(:search) OR LOWER(r.profile_url) LIKE LOWER(:search) OR LOWER(r.notes) LIKE LOWER(:search))';
    $params[':search'] = '%' . $search . '%';
}

$whereSql = !empty($where) ? (' WHERE ' . implode(' AND ', $where)) : '';

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM scan_results r{$whereSql}");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$orderBy = $sortByKey === 'id' ? 'r.scan_id DESC, r.id ASC' : "{$sortCol} {$sortDir}, r.scan_id DESC, r.id ASC";

$sql = "SELECT r.id, r.scan_id, s.status AS scan_status, r.company_name, r.website, r.date_checked,
               r.platform, r.status, r.profile_url, r.found_at, r.notes, r.created_at
        FROM scan_results r
        JOIN scans s ON s.id = r.scan_id{$whereSql}
        ORDER BY {$orderBy}
        LIMIT :limit OFFSET :offset";

$stmt = $pdo->prepare($sql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$results = $stmt->fetchAll();
$scanStates = [];
foreach ($results as &$result) {
    $resultScanId = (int)$result['scan_id'];
    if (!array_key_exists($resultScanId, $scanStates)) {
        $scanStates[$resultScanId] = refresh_scan_process_state($pdo, $resultScanId);
    }
    if ($scanStates[$resultScanId]) {
        $result['scan_status'] = $scanStates[$resultScanId]['status'];
    }
}
unset($result);

$companies = $pdo->query('SELECT DISTINCT company_name FROM scan_results ORDER BY LOWER(company_name) ASC')->fetchAll(PDO::FETCH_COLUMN);

json_response([
    'success' => true,
    'results' => $results,
    'companies' => $companies,
    'pagination' => [
        'page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'total_pages' => $totalPages,
    ],
]);
