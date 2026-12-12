<?php
/**
 * GET /backend/api/export_csv.php
 * - ?action=summary : Returns company-wise, platform-wise, and analytical summaries as JSON.
 * - ?type=csv       : Downloads real scan results as CSV (supports filters).
 * - ?type=report    : Downloads a Markdown scan report generated from SQLite.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../services/scanner.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed.', 405);
}

$pdo = get_db();
$action = trim((string)($_GET['action'] ?? ''));

if ($action === 'summary') {
    $companySummary = $pdo->query("
        SELECT
            s.id AS scan_id,
            s.company_name,
            s.website_url,
            s.status AS scan_status,
            s.created_at,
            COUNT(r.id) AS total_platforms_checked,
            SUM(CASE WHEN r.status = 'Found' THEN 1 ELSE 0 END) AS found_count,
            SUM(CASE WHEN r.status = 'Not Found' THEN 1 ELSE 0 END) AS not_found_count,
            SUM(CASE WHEN r.status = 'Unverified' THEN 1 ELSE 0 END) AS unverified_count,
            SUM(CASE WHEN r.status IN ('Website Unavailable', 'Failed') THEN 1 ELSE 0 END) AS unavailable_count,
            SUM(CASE WHEN r.status IN ('Website Unavailable', 'Failed') THEN 1 ELSE 0 END) AS unavailable_or_failed_count
        FROM scans s
        LEFT JOIN scan_results r ON r.scan_id = s.id
        GROUP BY s.id
        ORDER BY s.id DESC
    ")->fetchAll();

    $platformRows = $pdo->query("
        SELECT
            platform,
            COUNT(*) AS total_checked,
            SUM(CASE WHEN status = 'Found' THEN 1 ELSE 0 END) AS found_count,
            SUM(CASE WHEN status = 'Not Found' THEN 1 ELSE 0 END) AS not_found_count,
            SUM(CASE WHEN status = 'Unverified' THEN 1 ELSE 0 END) AS unverified_count,
            SUM(CASE WHEN status IN ('Website Unavailable', 'Failed') THEN 1 ELSE 0 END) AS failed_count
        FROM scan_results
        GROUP BY platform
    ")->fetchAll();

    $map = [];
    foreach ($platformRows as $row) {
        $map[$row['platform']] = $row;
    }

    $platformSummary = [];
    foreach (ALLOWED_PLATFORMS as $p) {
        $row = $map[$p] ?? [
            'platform' => $p,
            'total_checked' => 0,
            'found_count' => 0,
            'not_found_count' => 0,
            'unverified_count' => 0,
            'failed_count' => 0,
        ];
        $found = (int)$row['found_count'];
        $notFound = (int)$row['not_found_count'];
        $unverified = (int)$row['unverified_count'];
        $unavailable = (int)$row['failed_count'];
        $eligible = $found + $notFound + $unverified;
        $rate = $eligible > 0 ? round(($found / $eligible) * 100, 1) : 0.0;

        $platformSummary[] = [
            'platform' => $p,
            'total_checked' => (int)$row['total_checked'],
            'eligible_checks' => $eligible,
            'found_count' => $found,
            'not_found_count' => $notFound,
            'unverified_count' => $unverified,
            'unavailable_count' => $unavailable,
            'failed_count' => $unavailable,
            'discovery_rate' => $rate,
            'found_rate' => $rate,
        ];
    }

    // Analytical highlights derived strictly from SQLite data
    $eligibleList = array_values(array_filter($platformSummary, static fn($p) => $p['eligible_checks'] > 0));
    usort($eligibleList, static fn($a, $b) => [$b['discovery_rate'], $b['found_count']] <=> [$a['discovery_rate'], $a['found_count']]);
    $bestPlatform = $eligibleList[0] ?? null;

    $notFoundList = array_values(array_filter($platformSummary, static fn($p) => $p['not_found_count'] > 0));
    usort($notFoundList, static fn($a, $b) => $b['not_found_count'] <=> $a['not_found_count']);
    $highestNotFoundPlatform = $notFoundList[0] ?? null;

    $topCompanies = $pdo->query("
        SELECT company_name, website_url, MAX(links_found) AS best_found, COUNT(*) AS scan_count
        FROM scans
        WHERE status = 'completed'
        GROUP BY LOWER(company_name)
        ORDER BY best_found DESC, company_name ASC
        LIMIT 5
    ")->fetchAll();

    $restrictedWebsites = $pdo->query("
        SELECT DISTINCT s.company_name, s.website_url, s.error_message, s.created_at
        FROM scans s
        INNER JOIN scan_results r ON r.scan_id = s.id
        WHERE r.status = 'Website Unavailable'
        ORDER BY s.id DESC
    ")->fetchAll();

    $statusDist = $pdo->query("
        SELECT status, COUNT(*) AS count
        FROM scan_results
        GROUP BY status
        ORDER BY count DESC
    ")->fetchAll();

    json_response([
        'success' => true,
        'company_summary' => $companySummary,
        'platform_summary' => $platformSummary,
        'analysis' => [
            'best_platform' => $bestPlatform,
            'highest_not_found_platform' => $highestNotFoundPlatform,
            'top_companies' => $topCompanies,
            'restricted_websites' => $restrictedWebsites,
            'status_distribution' => $statusDist,
        ],
    ]);
}

$scanId = isset($_GET['scan_id']) && $_GET['scan_id'] !== '' ? (int)$_GET['scan_id'] : null;
$company = trim((string)($_GET['company'] ?? ''));
$platform = trim((string)($_GET['platform'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));
$search = trim((string)($_GET['search'] ?? ''));
$type = trim((string)($_GET['type'] ?? 'csv'));

$where = [];
$params = [];
if ($scanId !== null && $scanId > 0) {
    $where[] = 'scan_id = :scan_id';
    $params[':scan_id'] = $scanId;
}
if ($company !== '') {
    $where[] = 'LOWER(company_name) LIKE LOWER(:company)';
    $params[':company'] = '%' . $company . '%';
}
if ($platform !== '' && in_array($platform, ALLOWED_PLATFORMS, true)) {
    $where[] = 'platform = :platform';
    $params[':platform'] = $platform;
}
$allowedStatuses = ['Found', 'Not Found', 'Unverified', 'Website Unavailable', 'Failed'];
if ($status !== '' && in_array($status, $allowedStatuses, true)) {
    $where[] = 'status = :status';
    $params[':status'] = $status;
}
if ($search !== '') {
    $where[] = '(LOWER(company_name) LIKE LOWER(:search) OR LOWER(platform) LIKE LOWER(:search) OR LOWER(profile_url) LIKE LOWER(:search) OR LOWER(notes) LIKE LOWER(:search))';
    $params[':search'] = '%' . $search . '%';
}

$sql = 'SELECT company_name, website, date_checked, platform, status, profile_url, found_at, notes
        FROM scan_results';
if (!empty($where)) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY scan_id DESC, id ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

if (empty($rows)) {
    json_error('No scan results available to export for the selected filters.', 404);
}

$timestamp = date('Ymd_His');

if ($type === 'report') {
    $filename = 'social_links_report_' . $timestamp . '.md';
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'wb');
    fwrite($out, "# Website Social Links Verification Report\n\n");
    fwrite($out, "Generated: " . date('Y-m-d H:i:s') . "\n");
    fwrite($out, "Total Records: " . count($rows) . "\n\n");

    $byCompany = [];
    foreach ($rows as $r) {
        $byCompany[$r['company_name']][] = $r;
    }

    foreach ($byCompany as $comp => $compRows) {
        $site = $compRows[0]['website'] ?? '';
        $date = $compRows[0]['date_checked'] ?? '';
        fwrite($out, "## {$comp}\n");
        fwrite($out, "- Website: {$site}\n");
        fwrite($out, "- Date Checked: {$date}\n\n");
        fwrite($out, "| Platform | Status | Profile URL | Found At | Notes |\n");
        fwrite($out, "|----------|--------|-------------|----------|-------|\n");
        foreach ($compRows as $r) {
            $plat = str_replace('|', '/', (string)$r['platform']);
            $stat = str_replace('|', '/', (string)$r['status']);
            $url = str_replace('|', '/', (string)($r['profile_url'] ?: '-'));
            $loc = str_replace('|', '/', (string)($r['found_at'] ?: '-'));
            $notes = str_replace(["|", "\r", "\n"], ['/', ' ', ' '], (string)($r['notes'] ?: '-'));
            fwrite($out, "| {$plat} | {$stat} | {$url} | {$loc} | {$notes} |\n");
        }
        fwrite($out, "\n");
    }

    fclose($out);
    exit;
}

$filename = 'social_links_export_' . $timestamp . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');

$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['Company Name', 'Website', 'Date Checked', 'Platform', 'Status', 'Profile URL', 'Found At', 'Notes']);

foreach ($rows as $row) {
    fputcsv($out, [
        $row['company_name'],
        $row['website'],
        $row['date_checked'],
        $row['platform'],
        $row['status'],
        $row['profile_url'],
        $row['found_at'],
        $row['notes'],
    ]);
}

fclose($out);
exit;
