<?php
/**
 * GET /backend/api/csrf_token.php
 * Returns a session-bound CSRF token for state-changing requests.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/security.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed.', 405);
}

json_response([
    'success' => true,
    'csrf_token' => get_csrf_token(),
]);
