<?php
/**
 * GET /backend/api/dashboard_stats.php?range=7d|30d|90d|all
 * Returns aggregated dashboard KPIs, platform distribution, discovery rates,
 * time-series trends, automated evidence-based insights, recent scans, and latest results.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../services/scanner.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed.', 405);
}

$pdo = get_db();

$range = trim((string)($_GET['range'] ?? 'all'));
$allowedRanges = ['7d' => 7, '30d' => 30, '90d' => 90, 'all' => null];
if (!array_key_exists($range, $allowedRanges)) {
    $range = 'all';
}
$days = $allowedRanges[$range];

$periodLabels = [
    '7d' => 'the last 7 days',
    '30d' => 'the last 30 days',
    '90d' => 'the last 90 days',
    'all' => 'all recorded scans',
];
$periodLabel = $periodLabels[$range];

$scanWhere = '';
$resultWhere = '';
$params = [];
if ($days !== null) {
    $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
    $scanWhere = 'WHERE created_at >= :cutoff';
    $resultWhere = 'WHERE s.created_at >= :cutoff';
    $params[':cutoff'] = $cutoff;
}

$scanStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_scans,
        COUNT(DISTINCT LOWER(company_name)) AS total_companies_scanned,
        COUNT(DISTINCT LOWER(website_url)) AS total_websites_processed,
        SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS successful_scans,
        SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_scans,
        SUM(CASE WHEN status = 'running' THEN 1 ELSE 0 END) AS running_scans,
        SUM(CASE WHEN status = 'queued' THEN 1 ELSE 0 END) AS queued_scans,
        SUM(CASE WHEN status IN ('queued', 'running', 'pausing', 'paused', 'stopping') THEN 1 ELSE 0 END) AS active_scans
    FROM scans
    {$scanWhere}
");
$scanStmt->execute($params);
$scanCounts = $scanStmt->fetch();

$resStmt = $pdo->prepare("
    SELECT
        SUM(CASE WHEN r.status = 'Found' THEN 1 ELSE 0 END) AS found_count,
        SUM(CASE WHEN r.status = 'Not Found' THEN 1 ELSE 0 END) AS not_found_count,
        SUM(CASE WHEN r.status = 'Unverified' THEN 1 ELSE 0 END) AS unverified_count,
        SUM(CASE WHEN r.status = 'Website Unavailable' THEN 1 ELSE 0 END) AS unavailable_count,
        SUM(CASE WHEN r.status = 'Failed' THEN 1 ELSE 0 END) AS failed_result_count,
        COUNT(DISTINCT CASE WHEN r.status = 'Website Unavailable' THEN r.scan_id END) AS unavailable_websites
    FROM scan_results r
    INNER JOIN scans s ON s.id = r.scan_id
    {$resultWhere}
");
$resStmt->execute($params);
$resultCounts = $resStmt->fetch();

$platStmt = $pdo->prepare("
    SELECT
        r.platform,
        SUM(CASE WHEN r.status = 'Found' THEN 1 ELSE 0 END) AS found_count,
        SUM(CASE WHEN r.status = 'Not Found' THEN 1 ELSE 0 END) AS not_found_count,
        SUM(CASE WHEN r.status = 'Unverified' THEN 1 ELSE 0 END) AS unverified_count,
        SUM(CASE WHEN r.status = 'Website Unavailable' THEN 1 ELSE 0 END) AS unavailable_count,
        SUM(CASE WHEN r.status = 'Failed' THEN 1 ELSE 0 END) AS failed_count,
        COUNT(*) AS total_count
    FROM scan_results r
    INNER JOIN scans s ON s.id = r.scan_id
    {$resultWhere}
    GROUP BY r.platform
");
$platStmt->execute($params);
$platformRows = $platStmt->fetchAll();

$platformMap = [];
foreach ($platformRows as $row) {
    $found = (int)$row['found_count'];
    $notFound = (int)$row['not_found_count'];
    $unverified = (int)$row['unverified_count'];
    $unavailable = (int)$row['unavailable_count'];
    $failed = (int)$row['failed_count'];
    $eligible = $found + $notFound + $unverified;

    $platformMap[$row['platform']] = [
        'platform' => $row['platform'],
        'found' => $found,
        'not_found' => $notFound,
        'unverified' => $unverified,
        'unavailable' => $unavailable,
        'failed' => $failed,
        'other' => $unverified + $unavailable + $failed,
        'eligible' => $eligible,
        'total' => (int)$row['total_count'],
        'discovery_rate' => $eligible > 0 ? round(($found / $eligible) * 100, 1) : 0.0,
    ];
}

$platformDistribution = [];
foreach (ALLOWED_PLATFORMS as $p) {
    $platformDistribution[] = $platformMap[$p] ?? [
        'platform' => $p,
        'found' => 0,
        'not_found' => 0,
        'unverified' => 0,
        'unavailable' => 0,
        'failed' => 0,
        'other' => 0,
        'eligible' => 0,
        'total' => 0,
        'discovery_rate' => 0.0,
    ];
}

// Time-series trends grouped by scan date
$trendStmt = $pdo->prepare("
    SELECT
        date(s.created_at) AS scan_date,
        COUNT(DISTINCT s.id) AS websites_scanned,
        COUNT(DISTINCT CASE WHEN s.status = 'completed' THEN s.id END) AS successful_scans,
        COUNT(DISTINCT CASE WHEN s.status = 'failed' THEN s.id END) AS failed_scans,
        SUM(CASE WHEN r.status = 'Found' THEN 1 ELSE 0 END) AS profiles_found
    FROM scans s
    LEFT JOIN scan_results r ON r.scan_id = s.id
    {$resultWhere}
    GROUP BY date(s.created_at)
    ORDER BY scan_date ASC
");
$trendStmt->execute($params);
$trends = array_map(static fn($r) => [
    'date' => $r['scan_date'],
    'websites_scanned' => (int)$r['websites_scanned'],
    'successful_scans' => (int)$r['successful_scans'],
    'failed_scans' => (int)$r['failed_scans'],
    'profiles_found' => (int)$r['profiles_found'],
], $trendStmt->fetchAll());

// Optional comparison with previous period when historical data exists
$periodComparison = null;
if ($days !== null) {
    $prevStart = date('Y-m-d H:i:s', strtotime('-' . ($days * 2) . ' days'));
    $prevEnd = date('Y-m-d H:i:s', strtotime("-{$days} days"));
    $prevStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_scans,
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS successful_scans
        FROM scans
        WHERE created_at >= :prev_start AND created_at < :prev_end
    ");
    $prevStmt->execute([':prev_start' => $prevStart, ':prev_end' => $prevEnd]);
    $prev = $prevStmt->fetch();
    $prevTotal = (int)($prev['total_scans'] ?? 0);
    if ($prevTotal > 0) {
        $currTotal = (int)($scanCounts['total_scans'] ?? 0);
        $currSuccess = (int)($scanCounts['successful_scans'] ?? 0);
        $prevSuccess = (int)($prev['successful_scans'] ?? 0);
        $periodComparison = [
            'prev_total_scans' => $prevTotal,
            'prev_successful_scans' => $prevSuccess,
            'scans_delta' => $currTotal - $prevTotal,
            'successful_delta' => $currSuccess - $prevSuccess,
        ];
    }
}

// Automated evidence-based insights
$insights = [];
$totalScans = (int)($scanCounts['total_scans'] ?? 0);
$foundTotal = (int)($resultCounts['found_count'] ?? 0);
$notFoundTotal = (int)($resultCounts['not_found_count'] ?? 0);
$unverifiedTotal = (int)($resultCounts['unverified_count'] ?? 0);
$unavailableWebsites = (int)($resultCounts['unavailable_websites'] ?? 0);

if ($totalScans > 0) {
    $eligiblePlatforms = array_filter($platformDistribution, static fn($p) => $p['eligible'] > 0);
    if (!empty($eligiblePlatforms)) {
        usort($eligiblePlatforms, static fn($a, $b) => [$b['discovery_rate'], $b['found']] <=> [$a['discovery_rate'], $a['found']]);
        $best = $eligiblePlatforms[0];
        $bestName = $best['platform'] === 'X' ? 'X (Twitter)' : $best['platform'];
        $insights[] = sprintf(
            '%s has the highest discovery rate among the six platforms in %s, with %d Found results out of %d eligible checks (%.1f%%).',
            $bestName,
            $periodLabel,
            $best['found'],
            $best['eligible'],
            $best['discovery_rate']
        );
    }

    $withNotFound = array_filter($platformDistribution, static fn($p) => $p['not_found'] > 0);
    if (!empty($withNotFound)) {
        usort($withNotFound, static fn($a, $b) => $b['not_found'] <=> $a['not_found']);
        $topMissing = $withNotFound[0];
        $topMissingName = $topMissing['platform'] === 'X' ? 'X (Twitter)' : $topMissing['platform'];
        $insights[] = sprintf(
            '%s has the most Not Found results in %s (%d of %d eligible checks).',
            $topMissingName,
            $periodLabel,
            $topMissing['not_found'],
            $topMissing['eligible']
        );
    }

    if ($unavailableWebsites > 0) {
        $insights[] = sprintf(
            '%d website%s encountered access restrictions or failed retrieval during scanning in %s (reported as Website Unavailable).',
            $unavailableWebsites,
            $unavailableWebsites === 1 ? '' : 's',
            $periodLabel
        );
    }

    if ($unverifiedTotal > 0) {
        $insights[] = sprintf(
            '%d candidate social link%s required manual review (Unverified) in %s.',
            $unverifiedTotal,
            $unverifiedTotal === 1 ? '' : 's',
            $periodLabel
        );
    }

    if ($periodComparison !== null) {
        $delta = $periodComparison['successful_delta'];
        if ($delta > 0) {
            $insights[] = sprintf(
                'Completed scans increased by %d compared with the previous %d-day period (%d vs. %d).',
                $delta,
                $days,
                (int)$scanCounts['successful_scans'],
                $periodComparison['prev_successful_scans']
            );
        } elseif ($delta < 0) {
            $insights[] = sprintf(
                'Completed scans decreased by %d compared with the previous %d-day period (%d vs. %d).',
                abs($delta),
                $days,
                (int)$scanCounts['successful_scans'],
                $periodComparison['prev_successful_scans']
            );
        }
    }
}

$recentScans = $pdo->query("
    SELECT id, company_name, website_url, use_browser, max_pages, status,
           links_found, missing_links, unverified_links, error_message,
           created_at, completed_at
    FROM scans
    ORDER BY id DESC
    LIMIT 6
")->fetchAll();

$latestResults = $pdo->query("
    SELECT r.id, r.scan_id, r.company_name, r.website, r.date_checked,
           r.platform, r.status, r.profile_url, r.found_at, r.notes
    FROM scan_results r
    ORDER BY r.id DESC
    LIMIT 12
")->fetchAll();

$unavailableCount = (int)($resultCounts['unavailable_count'] ?? 0);

json_response([
    'success' => true,
    'range' => $range,
    'period_label' => $periodLabel,
    'kpis' => [
        'total_companies_scanned' => (int)($scanCounts['total_companies_scanned'] ?? 0),
        'total_social_links_found' => $foundTotal,
        'total_missing_links' => $notFoundTotal + $unavailableCount,
        'total_websites_processed' => (int)($scanCounts['total_websites_processed'] ?? 0),
        'successful_scans' => (int)($scanCounts['successful_scans'] ?? 0),
        'failed_scans' => (int)($scanCounts['failed_scans'] ?? 0),
        'active_scans' => (int)($scanCounts['active_scans'] ?? 0),
        'total_scans' => $totalScans,
    ],
    'detailed_kpis' => [
        'total_websites_scanned' => $totalScans,
        'distinct_websites' => (int)($scanCounts['total_websites_processed'] ?? 0),
        'found' => $foundTotal,
        'not_found' => $notFoundTotal,
        'unverified' => $unverifiedTotal,
        'website_unavailable' => $unavailableCount,
        'unavailable_websites' => $unavailableWebsites,
        'successful_scans' => (int)($scanCounts['successful_scans'] ?? 0),
        'failed_scans' => (int)($scanCounts['failed_scans'] ?? 0),
        'running_scans' => (int)($scanCounts['running_scans'] ?? 0),
        'queued_scans' => (int)($scanCounts['queued_scans'] ?? 0),
    ],
    'period_comparison' => $periodComparison,
    'platform_distribution' => $platformDistribution,
    'trends' => $trends,
    'insights' => $insights,
    'recent_scans' => $recentScans,
    'latest_results' => $latestResults,
]);
