<?php
/**
 * Shared HTTP entry point of the mobile JSON API: response helpers and
 * thin backward-compatible wrappers delegating to MobileAuthService (L2).
 */
if (!defined('AIPBX_NO_SESSION')) {
    define('AIPBX_NO_SESSION', true);
}
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../src/services/MobileAuthService.php';
require_once __DIR__ . '/../../src/bootstrap_hooks.php';

/**
 * Common JSON/CORS headers; answers the CORS preflight (OPTIONS) and ends it.
 */
function mobileApiStart(string $methods = 'GET, POST, OPTIONS'): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, private');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-App-Language');
    header('Access-Control-Allow-Methods: ' . $methods);
    // Messages in the language picked in the app (X-App-Language: en|tr; else
    // Accept-Language); English when neither names a supported language.
    $lang = strtolower(substr((string) ($_SERVER['HTTP_X_APP_LANGUAGE'] ?? $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 2));
    $GLOBALS['AIPBX_REQUEST_LANGUAGE'] = isset(UI_LANGUAGES[$lang]) ? $lang : DEFAULT_UI_LANGUAGE;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

/** Sends a JSON response with the given HTTP status and ends the request. */
function mobileJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Shorthand for an error response: {"success": false, "error": ...}. */
function mobileError(string $error, int $status, array $extra = []): never
{
    mobileJson(['success' => false] + $extra + ['error' => $error], $status);
}

/** JSON request body as an array (bounded to 1 MiB; empty when body is not JSON). */
function mobileInput(): array
{
    $raw = (string) file_get_contents('php://input', false, null, 0, 1048577);
    if (strlen($raw) > 1048576) {
        mobileError(t('mobile_api.invalid_request'), 413);
    }
    $json = json_decode($raw, true);
    return is_array($json) ? $json : [];
}

function getMobileTokenSecret(): string
{
    return MobileAuthService::tokenSecret();
}

function mobileTokenPayload(int $userId, int $expiresAt, int $epoch): string
{
    return MobileAuthService::tokenPayload($userId, $expiresAt, $epoch);
}

function generateMobileToken($user, int $ttl = 2592000): string
{
    return MobileAuthService::generateToken($user, $ttl);
}

/**
 * Extract Bearer token from HTTP Authorization header.
 */
function getMobileBearerToken(): ?string
{
    $headers = null;
    if (isset($_SERVER['Authorization'])) {
        $headers = trim((string) $_SERVER['Authorization']);
    } elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $headers = trim((string) $_SERVER['HTTP_AUTHORIZATION']);
    } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $headers = trim((string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    } elseif (function_exists('apache_request_headers')) {
        $requestHeaders = apache_request_headers();
        $requestHeaders = array_combine(array_map('ucwords', array_keys($requestHeaders)), array_values($requestHeaders));
        if (isset($requestHeaders['Authorization'])) {
            $headers = trim((string) $requestHeaders['Authorization']);
        }
    }

    if (!empty($headers) && preg_match('/Bearer\s+(\S+)/i', $headers, $matches)) {
        return $matches[1];
    }

    return null;
}

function validateMobileToken(?string $token): ?array
{
    return MobileAuthService::validateToken($token);
}

function mobileUserHasRole(array $user, string $role): bool
{
    return MobileAuthService::userHasRole($user, $role);
}

function mobileUserHasPermission(array $user, string $module, string $action = 'view'): bool
{
    return MobileAuthService::userHasPermission($user, $module, $action);
}

function requireMobilePermission(array $user, string $module, string $action = 'view'): void
{
    if (!MobileAuthService::userHasPermission($user, $module, $action)) {
        mobileError(t('api.err_no_permission'), 403);
    }
}

/**
 * Require valid mobile authentication or terminate with 401.
 */
function requireMobileAuth(): array
{
    $token = getMobileBearerToken();
    $user = MobileAuthService::validateToken($token);

    if (!$user) {
        header('Content-Type: application/json; charset=utf-8');
        mobileError(t('mobile_api.unauthorized'), 401);
    }

    return $user;
}

function buildMobileLoginResponse(array $user): array
{
    return MobileAuthService::buildLoginResponse($user);
}

function mobileVideoSettings(?string $phoneModes): array
{
    return MobileAuthService::videoSettings($phoneModes);
}
