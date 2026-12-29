<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/pending_sync.php';
require_once dirname(__DIR__) . '/audit_log.php';
require_once dirname(__DIR__) . '/core/ApiResponse.php';
require_once dirname(__DIR__) . '/core/ApiRequestContext.php';
require_once dirname(__DIR__) . '/core/PluginState.php';
require_once dirname(__DIR__) . '/core/ResourceNormalizer.php';
require_once dirname(__DIR__) . '/core/PluginManager.php';
require_once dirname(__DIR__) . '/services/WebhookService.php';
require_once dirname(__DIR__) . '/services/RingGroupService.php';
require_once dirname(__DIR__) . '/services/ConferenceService.php';
require_once dirname(__DIR__) . '/services/MeetingService.php';
require_once dirname(__DIR__) . '/services/BossSecretaryService.php';
require_once dirname(__DIR__) . '/services/DialPermissionService.php';
require_once dirname(__DIR__) . '/services/PhonebookService.php';
require_once __DIR__ . '/api/ApiV1OpenApi.php';
require_once __DIR__ . '/api/ApiV1PbxHandlers.php';

/**
 * Full-Coverage REST API v1 Dispatcher (`/api/v1/*`).
 */
final class ApiV1Controller
{
    public static function serve(string $path): never
    {
        // CORS preflight support for API clients
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, X-CSRF-Token');

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        $rel = trim(substr($path, strlen('/api/v1')), '/');
        if ($rel === '' || $rel === 'openapi.json') {
            ApiV1OpenApi::serve();
        }

        // Authenticate Bearer token (or active admin session)
        $segments = array_values(array_filter(explode('/', $rel), fn($s) => $s !== ''));
        $domain = $segments[0] ?? '';
        ApiRequestContext::authenticate($domain === 'clientfence' ? 'clientfence:write' : null);

        $idOrSub = $segments[1] ?? null;
        $subAction = $segments[2] ?? null;
        $subId = $segments[3] ?? null;

        try {
            switch ($domain) {
                case 'system':
                    self::handleSystem($method, (string)$idOrSub);
                case 'users':
                    self::handleUsers($method, $idOrSub, $subAction);
                case 'roles':
                    self::handleRoles($method, $idOrSub);
                case 'extensions':
                    ApiV1PbxHandlers::handleExtensions($method, $idOrSub, $subAction);
                case 'clientfence':
                    self::handleClientFence($method, $idOrSub, $subAction, $subId);
                case 'trunks':
                    ApiV1PbxHandlers::handleTrunks($method, $idOrSub, $subAction);
                case 'did-routes':
                    ApiV1PbxHandlers::handleDidRoutes($method, $idOrSub, $subAction);
                case 'outbound-routes':
                    ApiV1PbxHandlers::handleOutboundRoutes($method, $idOrSub, $subAction);
                case 'ivrs':
                    ApiV1PbxHandlers::handleIvrs($method, $idOrSub, $subAction, $subId);
                case 'time-conditions':
                    ApiV1PbxHandlers::handleTimeConditions($method, $idOrSub, $subAction);
                case 'time-groups':
                    ApiV1PbxHandlers::handleTimeGroups($method, $idOrSub, $subAction);
                case 'ring-groups':
                    ApiV1PbxHandlers::handleRingGroups($method, $idOrSub, $subAction);
                case 'conferences':
                    ApiV1PbxHandlers::handleConferences($method, $idOrSub, $subAction);
                case 'meetings':
                    ApiV1PbxHandlers::handleMeetings($method, $idOrSub, $subAction);
                case 'boss-secretary':
                    ApiV1PbxHandlers::handleBossSecretary($method, $idOrSub, $subAction);
                case 'dial-permissions':
                    ApiV1PbxHandlers::handleDialPermissions($method, $idOrSub, $subAction);
                case 'feature-codes':
                    ApiV1PbxHandlers::handleFeatureCodes($method, $idOrSub, $subAction);
                case 'hangup-actions':
                    ApiV1PbxHandlers::handleHangupActions($method, $idOrSub, $subAction);
                case 'queues':
                    ApiV1PbxHandlers::handleQueues($method, $idOrSub, $subAction);
                case 'calls':
                    ApiV1PbxHandlers::handleCalls($method, (string)$idOrSub, $subAction);
                case 'cdr':
                    ApiV1PbxHandlers::handleCdr($method, $idOrSub);
                case 'voicemails':
                    ApiV1PbxHandlers::handleVoicemails($method, $idOrSub);
                case 'recordings':
                    ApiV1PbxHandlers::handleRecordings($method, $idOrSub, $subAction);
                case 'announcements':
                    self::handleAnnouncements($method, $idOrSub, $subAction);
                case 'phones':
                    self::handlePhones($method, $idOrSub, $subAction);
                case 'web-widgets':
                    self::handleWebWidgets($method, $idOrSub, $subAction);
                case 'webhooks':
                    self::handleWebhooks($method, $idOrSub, $subAction);
                case 'contacts':
                    self::handleContacts($method, $idOrSub, $subAction);
                case 'plugins':
                    self::handlePlugins($method, $idOrSub, $subAction, $subId, $segments[4] ?? null);
                default:
                    ApiResponse::error('NOT_FOUND', "Unknown API v1 endpoint: /api/v1/{$rel}", 404);
            }
        } catch (\Throwable $e) {
            error_log('[ApiV1] ' . $e->getMessage());
            ApiResponse::error('SERVER_ERROR', 'Internal server error.', 500);
        }
    }

    private static function handleClientFence(string $method, ?string $order, ?string $action, ?string $extra): never
    {
        $token = ApiRequestContext::tokenRow();
        if (!$token) {
            ApiResponse::error('UNAUTHORIZED', 'A dedicated ClientFence API token is required.', 401);
        }
        ApiRequestContext::requireScope('clientfence:write');
        header('Cache-Control: no-store');
        $orderId = filter_var($order, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($orderId === false || $extra !== null) {
            ApiResponse::error('INVALID_ORDER', 'A positive ClientFence order ID is required.', 400);
        }
        $operation = match (true) {
            $method === 'PUT' && $action === null => 'activate',
            $method === 'GET' && $action === null => 'status',
            $method === 'DELETE' && $action === null => 'delete',
            $method === 'POST' && in_array($action, ['suspend', 'resume', 'cancel', 'pairing'], true) => $action,
            default => null,
        };
        if ($operation === null) {
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported ClientFence order operation.', 405);
        }
        require_once dirname(__DIR__) . '/services/ClientFenceOrderService.php';
        try {
            $result = ClientFenceOrderService::process((int) $token['id'], $orderId, $operation, ApiRequestContext::csrfToken());
        } catch (ClientFenceLiveSipException $e) {
            ApiResponse::error('CLIENTFENCE_LIVE_SIP_UNCONFIRMED', $e->getMessage(), 503, $e->order);
        } catch (DomainException $e) {
            $code = (int) $e->getCode();
            ApiResponse::error('CLIENTFENCE_ORDER', $e->getMessage(), ($code >= 400 && $code <= 599) ? $code : 400);
        }
        ApiResponse::success($result);
    }

    // ------------------------------------------------------------------ System

    private static function handleSystem(string $method, string $sub): never
    {
        if ($sub === 'info' && $method === 'GET') {
            ApiRequestContext::requireScope('system:read');
            ApiResponse::success([
                'version'            => defined('AIPBX_VERSION') ? AIPBX_VERSION : 'dev',
                'site_title'         => getSystemSetting('site_title', 'AiPBX'),
                'php_version'        => PHP_VERSION,
                'timezone'           => date_default_timezone_get(),
                'server_time'        => date(DATE_ATOM),
                'pending_sync_count' => getPendingSyncCount(),
            ]);
        }

        if ($sub === 'health' && $method === 'GET') {
            ApiRequestContext::requireScope('system:read');
            require_once dirname(__DIR__) . '/services/HealthService.php';
            ApiResponse::success([
                'summary' => HealthService::summary(time()),
                'checks'  => HealthService::checks(),
            ]);
        }

        if ($sub === 'pending-sync' && $method === 'GET') {
            ApiRequestContext::requireScope('system:read');
            ApiResponse::success([
                'count'   => getPendingSyncCount(),
                'domains' => getPendingSyncList(),
            ]);
        }

        if ($sub === 'apply-sync' && $method === 'POST') {
            ApiRequestContext::requireScope('system:write');
            require_once dirname(__DIR__) . '/asterisk_sync.php';
            $res = applyPendingSync($_SESSION['user_id'] ?? null);
            $failed = array_filter($res, fn($r) => empty($r['success']));
            if (!empty($failed)) {
                ApiResponse::error('SYNC_FAILED', 'One or more Asterisk domains failed to apply and were rolled back.', 422, $res);
            }
            ApiResponse::success(['applied_domains' => $res]);
        }

        if ($sub === 'audit-log' && $method === 'GET') {
            ApiRequestContext::requireScope('system:read');
            $pg = ApiRequestContext::pagination(50, 200);
            $total = (int)DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_audit_log');
            $rows = DBHelper::fetchAll(
                "SELECT * FROM sys_audit_log ORDER BY id DESC LIMIT {$pg['per_page']} OFFSET {$pg['offset']}"
            );
            ApiResponse::success($rows, [
                'page'     => $pg['page'],
                'per_page' => $pg['per_page'],
                'total'    => $total,
            ]);
        }

        if ($sub === 'settings' && $method === 'GET') {
            ApiRequestContext::requireScope('system:read');
            require_once dirname(__DIR__) . '/services/QueueStats.php';
            $allowedKeys = [
                'site_title', 'brand_title', 'brand_sub', 'site_logo_type',
                'site_logo_icon', 'site_logo_image', 'site_logo_image_dark',
                'site_logo_style', 'site_favicon_url', 'system_default_language',
                'pjsip_wss_port', 'pjsip_udp_port', 'pjsip_external_ip',
                'pjsip_local_net', 'pjsip_codecs', 'pjsip_wired_codecs',
                'pjsip_user_agent', 'pjsip_direct_media', 'pjsip_rtp_symmetric',
                'pjsip_use_ptime', 'codecs_genericplc_on_equal_codecs',
                'pjsip_qualify_frequency', 'pjsip_internal_dial_timeout',
                'pjsip_external_dial_timeout', 'rtp_start', 'rtp_end',
                'udptl_start', 'udptl_end', 'udptl_checksums',
                'google_oauth_enabled', 'teams_enabled', 'teams_domain',
                'cc_sla_threshold_seconds',
            ];
            $placeholders = implode(',', array_fill(0, count($allowedKeys), '?'));
            $rows = DBHelper::fetchAll(
                "SELECT setting_key, setting_value FROM sys_settings
                 WHERE setting_key IN ({$placeholders})
                 ORDER BY setting_key ASC",
                $allowedKeys
            );
            $settings = [];
            foreach ($rows as $r) {
                $settings[$r['setting_key']] = $r['setting_value'];
            }
            $settings['cc_sla_threshold_seconds'] = (string) QueueStats::slaThreshold();
            ApiResponse::success($settings);
        }

        if ($sub === 'settings' && in_array($method, ['PATCH', 'PUT'], true)) {
            ApiRequestContext::requireScope('system:write');
            require_once dirname(__DIR__) . '/services/QueueStats.php';
            $body = ApiRequestContext::jsonBody();
            $updated = [];
            if (array_key_exists('cc_sla_threshold_seconds', $body)) {
                $val = filter_var($body['cc_sla_threshold_seconds'], FILTER_VALIDATE_INT);
                if ($val === false) {
                    ApiResponse::error(
                        'VALIDATION_ERROR',
                        sprintf('cc_sla_threshold_seconds must be an integer between %d and %d.', QueueStats::SLA_MIN_SECONDS, QueueStats::SLA_MAX_SECONDS),
                        422
                    );
                }
                try {
                    $saved = QueueStats::saveSlaThreshold((int) $val);
                } catch (\InvalidArgumentException $e) {
                    ApiResponse::error('VALIDATION_ERROR', $e->getMessage(), 422);
                }
                $updated['cc_sla_threshold_seconds'] = (string) $saved;
            }
            if ($updated === []) {
                ApiResponse::error('VALIDATION_ERROR', 'No supported writable settings provided (supported: cc_sla_threshold_seconds).', 422);
            }
            ApiResponse::success($updated);
        }

        ApiResponse::error('NOT_FOUND', "Unknown system endpoint: /api/v1/system/{$sub}", 404);
    }

    // ------------------------------------------------------------------ Users & Roles

    private static function userHasAdminRole(int $userId, ?string $primaryRole = null): bool
    {
        if ($primaryRole === 'admin') {
            return true;
        }
        $row = DBHelper::fetchColumn(
            "SELECT 1 FROM sys_users u
             WHERE u.id = ?
               AND (u.role = 'admin' OR EXISTS (SELECT 1 FROM sys_user_roles r WHERE r.user_id = u.id AND r.role_key = 'admin'))
             LIMIT 1",
            [$userId]
        );
        return $row !== false;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function payloadRequestsAdminRole(array $payload): bool
    {
        if (isset($payload['role']) && strtolower(trim((string) $payload['role'])) === 'admin') {
            return true;
        }
        if (isset($payload['roles']) && is_array($payload['roles'])) {
            foreach ($payload['roles'] as $r) {
                if (strtolower(trim((string) $r)) === 'admin') {
                    return true;
                }
            }
        }
        return false;
    }

    private static function requireWildcardForAdminMutation(): void
    {
        if (!in_array('*', ApiRequestContext::grantedScopes(), true)) {
            ApiResponse::error(
                'FORBIDDEN_SCOPE',
                'Creating, modifying, or deleting administrator accounts requires full wildcard (*) API scope.',
                403
            );
        }
    }

    private static function handleUsers(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($method === 'GET' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('users:read');
            $pg = ApiRequestContext::pagination(50, 200);
            $where = '1=1';
            $params = [];
            if (!empty($_GET['role'])) {
                $where .= ' AND role = ?';
                $params[] = (string)$_GET['role'];
            }
            if (!empty($_GET['q'])) {
                $where .= " AND (username LIKE ? ESCAPE '\\\\' OR full_name LIKE ? ESCAPE '\\\\' OR extension LIKE ? ESCAPE '\\\\' OR email LIKE ? ESCAPE '\\\\')";
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)$_GET['q']));
                $q = '%' . $escaped . '%';
                array_push($params, $q, $q, $q, $q);
            }
            $total = (int)DBHelper::fetchColumn("SELECT COUNT(*) FROM sys_users WHERE {$where}", $params);
            $rows = DBHelper::fetchAll(
                "SELECT * FROM sys_users WHERE {$where} ORDER BY id ASC LIMIT {$pg['per_page']} OFFSET {$pg['offset']}",
                $params
            );
            ApiResponse::success(ResourceNormalizer::sanitizeList($rows), [
                'page'     => $pg['page'],
                'per_page' => $pg['per_page'],
                'total'    => $total,
            ]);
        }

        if ($method === 'GET' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('users:read');
            $row = DBHelper::fetchOne('SELECT * FROM sys_users WHERE id = ?', [(int)$idStr]);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'User not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }

        if ($method === 'POST' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('users:write');
            $body = ApiRequestContext::jsonBody();
            $body['user_id'] = 0;
            if (self::payloadRequestsAdminRole($body)) {
                self::requireWildcardForAdminMutation();
            }
            $res = UserService::saveUser($body);
            $saved = !empty($res['success'])
                ? DBHelper::fetchOne('SELECT * FROM sys_users WHERE id = ?', [DBHelper::lastSavedId()])
                : null;
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null, 201);
        }

        if ($method === 'POST' && $idStr !== null && $subAction === 'toggle') {
            ApiRequestContext::requireScope('users:write');
            $target = DBHelper::fetchOne('SELECT id, role FROM sys_users WHERE id = ?', [(int)$idStr]);
            if (!$target) {
                ApiResponse::error('NOT_FOUND', 'User not found.', 404);
            }
            if (self::userHasAdminRole((int) $target['id'], (string) ($target['role'] ?? ''))) {
                self::requireWildcardForAdminMutation();
            }
            $res = PBXHelper::toggleStatus('sys_users', (int)$idStr, ApiRequestContext::csrfToken());
            $saved = DBHelper::fetchOne('SELECT * FROM sys_users WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('users:write');
            $existing = DBHelper::fetchOne('SELECT * FROM sys_users WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'User not found.', 404);
            }
            $body = ApiRequestContext::jsonBody();
            if (self::userHasAdminRole((int) $existing['id'], (string) ($existing['role'] ?? '')) || self::payloadRequestsAdminRole($body)) {
                self::requireWildcardForAdminMutation();
            }
            $payload = ResourceNormalizer::mergeForService('user', $existing, $body);
            $res = UserService::saveUser($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM sys_users WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if ($method === 'DELETE' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('users:write');
            $target = DBHelper::fetchOne('SELECT id, role FROM sys_users WHERE id = ?', [(int)$idStr]);
            if (!$target) {
                ApiResponse::error('NOT_FOUND', 'User not found.', 404);
            }
            if (self::userHasAdminRole((int) $target['id'], (string) ($target['role'] ?? ''))) {
                self::requireWildcardForAdminMutation();
            }
            $res = UserService::deleteUser((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        ApiResponse::error('METHOD_NOT_ALLOWED', "Unsupported method {$method} for /api/v1/users", 405);
    }

    private static function handleRoles(string $method, ?string $sub = null): never
    {
        if ($sub !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$sub}", 404);
        }
        if ($method === 'GET') {
            ApiRequestContext::requireScope('users:read');
            require_once dirname(__DIR__) . '/repositories/RoleRepository.php';
            ApiResponse::success([
                'roles'       => RoleRepository::allWithUserCount(),
                'permissions' => RoleRepository::allPermissionsMap(),
            ]);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/roles', 405);
    }

    // ------------------------------------------------------------------ Announcements & Phones

    private static function handleAnnouncements(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        if ($method === 'GET') {
            ApiRequestContext::requireScope('sounds:read');
            ApiResponse::success(DBHelper::fetchAll('SELECT * FROM pbx_announcements ORDER BY id ASC'));
        }
        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('sounds:write');
            $body = ApiRequestContext::jsonBody();
            $body['anc_id'] = 0;
            $body['announcement_id'] = 0;
            $res = SoundService::saveAnnouncement($body);
            ApiResponse::fromServiceResult($res, null, 201);
        }
        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('sounds:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_announcements WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Announcement not found.', 404);
            }
            $payload = array_merge($existing, ApiRequestContext::jsonBody());
            $payload['anc_id'] = (int)$idStr;
            $res = SoundService::saveAnnouncement($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_announcements WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved);
        }
        if ($method === 'DELETE' && $idStr !== null) {
            ApiRequestContext::requireScope('sounds:write');
            $res = SoundService::deleteAnnouncement((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/announcements', 405);
    }

    private static function handlePhones(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        if ($method === 'GET' && $idStr === null) {
            ApiRequestContext::requireScope('devices:read');
            ApiResponse::success(ResourceNormalizer::sanitizeList(DBHelper::fetchAll('SELECT * FROM pbx_phones ORDER BY id ASC')));
        }
        if ($method === 'GET') {
            ApiRequestContext::requireScope('devices:read');
            $row = null;
            if (ctype_digit($idStr)) {
                $row = DBHelper::fetchOne('SELECT * FROM pbx_phones WHERE id = ? LIMIT 1', [(int) $idStr]);
            } else {
                require_once __DIR__ . '/../services/phones/PhoneModels.php';
                $mac = PhoneModels::normalizeMac($idStr);
                if ($mac !== '') {
                    $row = DBHelper::fetchOne('SELECT * FROM pbx_phones WHERE mac = ? LIMIT 1', [$mac]);
                }
            }
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Phone device not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/phones', 405);
    }

    // ------------------------------------------------------------------ Webhooks

    private static function handleWebhooks(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($method === 'GET' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('system:read');
            ApiResponse::success([
                'webhooks'         => WebhookService::all(),
                'supported_events' => WebhookService::SUPPORTED_EVENTS,
            ]);
        }
        if ($method === 'POST' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('system:write');
            $body = ApiRequestContext::jsonBody();
            $body['id'] = 0;
            $body['webhook_id'] = 0;
            $res = WebhookService::save($body);
            ApiResponse::fromServiceResult($res, null, 201);
        }
        if ($method === 'POST' && $idStr !== null && $subAction === 'test') {
            ApiRequestContext::requireScope('system:write');
            $res = WebhookService::sendTestPing((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }
        if ($method === 'DELETE' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('system:write');
            $res = WebhookService::delete((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/webhooks', 405);
    }

    // ------------------------------------------------------------------ Contacts

    /**
     * The address book. GET ?q= searches names, companies, e-mails and numbers in any
     * spelling; GET /contacts/lookup?number= is the caller lookup a CRM or a screen pop
     * uses. POST with an external_id updates the contact stored with it (CRM sync).
     */
    private static function handleContacts(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        if ($method === 'GET' && $idStr === 'lookup') {
            ApiRequestContext::requireScope('contacts:read');
            ApiResponse::success(PhonebookService::findByNumber((string) ($_GET['number'] ?? '')));
        }
        if ($method === 'GET' && $idStr === null) {
            ApiRequestContext::requireScope('contacts:read');
            $pg = ApiRequestContext::pagination(50, 500);
            [$rows, $total] = PhonebookService::search((string) ($_GET['q'] ?? ''), $pg['per_page'], $pg['offset']);
            ApiResponse::success($rows, ['page' => $pg['page'], 'per_page' => $pg['per_page'], 'total' => $total]);
        }
        $id = $idStr !== null && ctype_digit($idStr) ? (int) $idStr : 0;
        if ($idStr !== null && $id === 0) {
            ApiResponse::error('NOT_FOUND', 'Contact not found.', 404);
        }
        if ($method === 'GET') {
            ApiRequestContext::requireScope('contacts:read');
            $row = PhonebookService::find($id);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Contact not found.', 404);
            }
            ApiResponse::success($row);
        }
        if (($method === 'POST' && $id === 0) || (in_array($method, ['PATCH', 'PUT'], true) && $id > 0)) {
            ApiRequestContext::requireScope('contacts:write');
            $body = ApiRequestContext::jsonBody();
            if ($id > 0) {
                $old = PhonebookService::find($id);
                if (!$old || $old['source'] !== 'manual') {
                    ApiResponse::error('NOT_FOUND', 'Contact not found or not editable (another directory owns it).', 404);
                }
                if ($method === 'PATCH') {
                    if (!array_key_exists('numbers', $body) && !array_key_exists('numbers_value', $body)
                        && (array_key_exists('phone_mobile', $body) || array_key_exists('phone_work', $body) || array_key_exists('phone_other', $body))) {
                        unset($old['numbers']);
                    }
                    $body += $old; // a PATCH keeps what it does not send
                }
            }
            [$newId, $err] = PhonebookService::store($id, $body);
            if ($newId === 0) {
                ApiResponse::error('VALIDATION_ERROR', t($err), 422);
            }
            writeAuditLog(null, 'phonebook', $newId, 'Phonebook contact saved over the API', $id > 0 ? 'update' : 'create', ApiRequestContext::userId());
            ApiResponse::success(PhonebookService::find($newId), [], $id > 0 ? 200 : 201);
        }
        if ($method === 'DELETE' && $id > 0) {
            ApiRequestContext::requireScope('contacts:write');
            if (!PhonebookService::delete($id)) {
                ApiResponse::error('NOT_FOUND', 'Contact not found or not deletable (another directory owns it).', 404);
            }
            writeAuditLog(null, 'phonebook', $id, 'Phonebook contact deleted over the API', 'delete', ApiRequestContext::userId());
            ApiResponse::success(['deleted' => $id]);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/contacts', 405);
    }

    // ------------------------------------------------------------------ Plugins

    private static function handlePlugins(string $method, ?string $slug, ?string $subAction, ?string $collection, ?string $itemKey): never
    {
        if ($method === 'GET' && $slug === null) {
            ApiRequestContext::requireScope('system:read');
            ApiResponse::success(PluginManager::allPlugins());
        }

        if ($slug === null || preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/D', $slug) !== 1) {
            ApiResponse::error('NOT_FOUND', 'Valid plugin slug is required.', 404);
        }

        // Only an enabled plugin's own worker token with explicit `plugin:<slug>` scope
        // (never wildcard `*` tokens or browser admin sessions) may read unmasked secrets.
        $tokenRow = ApiRequestContext::tokenRow();
        $isOwnPluginWorker = $tokenRow !== null
            && (string) ($tokenRow['plugin_slug'] ?? '') === $slug
            && PluginState::isEnabled($slug)
            && in_array('plugin:' . $slug, ApiRequestContext::grantedScopes(), true);

        if ($subAction === null && $method === 'GET') {
            if (!$isOwnPluginWorker) {
                ApiRequestContext::requireScope('system:read');
            }
            $p = PluginManager::getPlugin($slug);
            if (!$p) {
                ApiResponse::error('NOT_FOUND', "Plugin '{$slug}' not found.", 404);
            }
            ApiResponse::success($p);
        }

        if ($subAction === 'enable' && $method === 'POST') {
            ApiRequestContext::requireScope('system:write');
            $res = PluginManager::enable($slug, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res, PluginManager::getPlugin($slug));
        }

        if ($subAction === 'disable' && $method === 'POST') {
            ApiRequestContext::requireScope('system:write');
            $res = PluginManager::disable($slug, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res, PluginManager::getPlugin($slug));
        }

        if ($subAction === 'settings') {
            if ($method === 'GET') {
                if (!$isOwnPluginWorker) {
                    ApiRequestContext::requireScope('system:read');
                }
                ApiResponse::success(PluginManager::getAllSettings($slug, !$isOwnPluginWorker));
            }
            if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                if (!$isOwnPluginWorker) {
                    ApiRequestContext::requireScope('system:write');
                }
                $res = PluginManager::savePluginSettings($slug, ApiRequestContext::jsonBody(), ApiRequestContext::csrfToken(), $method === 'PATCH');
                ApiResponse::fromServiceResult($res, PluginManager::getAllSettings($slug, true));
            }
        }

        if ($subAction === 'kv' && $collection !== null) {
            if (preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $collection) !== 1
                || ($itemKey !== null && preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $itemKey) !== 1)) {
                ApiResponse::error('VALIDATION_ERROR', 'Invalid plugin KV collection or key.', 422);
            }
            if ($method === 'GET' && $itemKey === null) {
                if (!$isOwnPluginWorker) {
                    ApiRequestContext::requireScope('system:read');
                }
                ApiResponse::success(PluginManager::kvList($slug, $collection));
            }
            if ($method === 'GET') {
                if (!$isOwnPluginWorker) {
                    ApiRequestContext::requireScope('system:read');
                }
                $item = PluginManager::kvGet($slug, $collection, $itemKey);
                if (!$item) {
                    ApiResponse::error('NOT_FOUND', 'KV item not found.', 404);
                }
                ApiResponse::success($item);
            }
            if (in_array($method, ['PUT', 'POST'], true) && $itemKey !== null) {
                if (!$isOwnPluginWorker) {
                    ApiRequestContext::requireScope('system:write');
                }
                $body = ApiRequestContext::jsonBody();
                unset($body['csrf_token']);
                $value = $body['value'] ?? $body;
                try {
                    PluginManager::kvSet($slug, $collection, $itemKey, $value);
                } catch (\InvalidArgumentException $e) {
                    ApiResponse::error('VALIDATION_ERROR', $e->getMessage(), 422);
                }
                // A plugin's own token writes its data all the time; an admin token changing it is worth a line.
                if (!$isOwnPluginWorker) {
                    writeAuditLog('plugins', 'plugin_kv', "{$slug}/{$collection}/{$itemKey}", "Plugin data changed through the API: {$slug}/{$collection}/{$itemKey}", 'update', ApiRequestContext::userId());
                }
                ApiResponse::success(PluginManager::kvGet($slug, $collection, $itemKey));
            }
            if ($method === 'DELETE' && $itemKey !== null) {
                if (!$isOwnPluginWorker) {
                    ApiRequestContext::requireScope('system:write');
                }
                PluginManager::kvDelete($slug, $collection, $itemKey);
                if (!$isOwnPluginWorker) {
                    writeAuditLog('plugins', 'plugin_kv', "{$slug}/{$collection}/{$itemKey}", "Plugin data deleted through the API: {$slug}/{$collection}/{$itemKey}", 'delete', ApiRequestContext::userId());
                }
                ApiResponse::success(['deleted' => true, 'key' => $itemKey]);
            }
        }

        ApiResponse::error('NOT_FOUND', "Unknown plugin endpoint for '{$slug}'.", 404);
    }

    // ------------------------------------------------------------------ Web Widgets

    private static function handleWebWidgets(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        require_once dirname(__DIR__) . '/services/WebWidgetService.php';
        if ($method === 'GET' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:read');
            $widgets = WebWidgetService::listWidgets();
            foreach ($widgets as &$w) {
                $w['token']  = (string)($w['public_id'] ?? '');
                $w['embed']  = WebWidgetService::embedCode($w);
                unset($w['sip_secret']);
            }
            unset($w);
            ApiResponse::success($widgets);
        }
        if ($method === 'GET') {
            ApiRequestContext::requireScope('pbx:read');
            $w = WebWidgetService::getWidget((int)$idStr);
            if (!$w) {
                ApiResponse::error('NOT_FOUND', 'Widget not found.', 404);
            }
            $w['token']  = (string)($w['public_id'] ?? '');
            $w['embed']  = WebWidgetService::embedCode($w);
            unset($w['sip_secret']);
            ApiResponse::success($w);
        }
        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('system:write');
            $data = ApiRequestContext::jsonBody();
            $data['id'] = 0;
            $data['csrf_token'] = ApiRequestContext::csrfToken();
            $res = WebWidgetService::saveWidget($data);
            ApiResponse::fromServiceResult($res, null, 201);
        }
        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('system:write');
            $existing = WebWidgetService::getWidget((int)$idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Widget not found.', 404);
            }
            $data = array_merge($existing, ApiRequestContext::jsonBody());
            $data['id'] = (int)$idStr;
            $data['csrf_token'] = ApiRequestContext::csrfToken();
            $res = WebWidgetService::saveWidget($data);
            $saved = WebWidgetService::getWidget((int)$idStr);
            if ($saved) {
                $saved['token'] = (string)($saved['public_id'] ?? '');
                $saved['embed'] = WebWidgetService::embedCode($saved);
                unset($saved['sip_secret']);
            }
            ApiResponse::fromServiceResult($res, $saved);
        }
        if ($method === 'DELETE' && $idStr !== null) {
            ApiRequestContext::requireScope('system:write');
            $res = WebWidgetService::deleteWidget((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/web-widgets', 405);
    }

    /**
     * Execute a loopback `/api/v1/*` request on behalf of an enabled plugin.
     *
     * @param array<string, mixed> $body
     * @return array{status_code: int, response: array<string, mixed>}
     */
    public static function invokeLoopback(string $method, string $path, array $body, string $pluginSlug): array
    {
        if (!PluginManager::isEnabled($pluginSlug)) {
            return [
                'status_code' => 403,
                'response'    => ['success' => false, 'error' => "Plugin '{$pluginSlug}' is disabled."],
            ];
        }

        $token = PluginManager::getSetting($pluginSlug, '_worker_api_token', '');
        if ($token === '') {
            $pluginMeta = PluginManager::getPlugin($pluginSlug);
            $declaredScopes = is_array($pluginMeta['scopes'] ?? null) && !empty($pluginMeta['scopes'])
                ? $pluginMeta['scopes']
                : ['pbx:read'];
            $token = ApiTokenService::issuePluginToken($pluginSlug, (string)($pluginMeta['name'] ?? $pluginSlug), $declaredScopes);
            PluginManager::setSetting($pluginSlug, '_worker_api_token', $token, true);
        }

        $normPath = str_starts_with($path, '/') ? $path : '/' . $path;
        if (!str_starts_with($normPath, '/api/v1/') || str_contains($normPath, '..') || preg_match('/[\x00-\x1F\x7F]/', $normPath) === 1) {
            return [
                'status_code' => 400,
                'response'    => ['success' => false, 'error' => 'Invalid loopback API path.'],
            ];
        }

        $url = 'https://127.0.0.1' . $normPath;
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status_code' => 500, 'response' => ['success' => false, 'error' => 'cURL init failed']];
        }

        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ];
        $raw = '';
        $maxBytes = 2 * 1024 * 1024;
        $opts = [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_PROXY          => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_WRITEFUNCTION  => static function ($curl, string $chunk) use (&$raw, $maxBytes): int {
                if (strlen($raw) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $raw .= $chunk;
                return strlen($chunk);
            },
        ];
        if (!in_array(strtoupper($method), ['GET', 'HEAD'], true) && !empty($body)) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $decoded = ($ok !== false && $raw !== '') ? json_decode($raw, true) : null;
        return [
            'status_code' => $code > 0 ? $code : 500,
            'response'    => is_array($decoded) ? $decoded : ['raw' => (string)$raw],
        ];
    }
}
