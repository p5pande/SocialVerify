<?php
/**
 * Security, CSRF protection, input validation, and JSON response helpers.
 */

declare(strict_types=1);

/**
 * Starts a PHP session securely if not already started (HTTP context only).
 */
function ensure_session(): void
{
    if (php_sapi_name() === 'cli') {
        return;
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
        ]);
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

/**
 * Returns the current session CSRF token.
 */
function get_csrf_token(): string
{
    ensure_session();
    return $_SESSION['csrf_token'];
}

/**
 * Validates the CSRF token from X-CSRF-Token header or request body.
 */
function require_csrf_token(): void
{
    ensure_session();
    $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $postToken = $_POST['csrf_token'] ?? '';
    $token = $headerToken !== '' ? $headerToken : $postToken;

    if ($token === '' || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        json_error('Invalid or missing CSRF token. Please refresh the page.', 403);
    }
}

/**
 * Sends a JSON response and terminates execution.
 */
function json_response(array $data, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Sends a JSON error response and terminates execution.
 */
function json_error(string $message, int $statusCode = 400, array $extra = []): void
{
    json_response(array_merge([
        'success' => false,
        'error' => $message,
    ], $extra), $statusCode);
}

/**
 * Reads and decodes a JSON request body.
 */
function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        json_error('Invalid JSON request payload.', 400);
    }
    return $decoded;
}

/**
 * Validates that a URL is a well-formed HTTP or HTTPS URL with a valid host.
 * Rejects file://, javascript:, data:, local/empty hosts, or malformed URLs.
 */
function validate_http_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 2048) {
        return null;
    }

    // Must explicitly start with http:// or https://
    if (!preg_match('#^https?://#i', $url)) {
        return null;
    }

    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return null;
    }

    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }

    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }

    $host = strtolower($parts['host']);
    // Reject obvious invalid hostnames without a dot (except localhost if needed? Better reject non-domain hosts or allow standard domain names)
    if (strpos($host, '.') === false && filter_var($host, FILTER_VALIDATE_IP) === false) {
        return null;
    }

    // Prevent shell metacharacters or control chars in URL
    if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
        return null;
    }

    return $url;
}
