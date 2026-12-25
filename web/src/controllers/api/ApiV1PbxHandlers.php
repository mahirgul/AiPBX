<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/asterisk_helper.php';
require_once dirname(__DIR__, 2) . '/services/RecordingStorage.php';
require_once dirname(__DIR__, 2) . '/services/MobilePairingService.php';

/**
 * PBX, Routing, Queue, and Call/CDR domain handlers for REST API v1 (`/api/v1/*`).
 */
final class ApiV1PbxHandlers
{
    // ------------------------------------------------------------------ Extensions

    /**
     * Deterministic lookup for /api/v1/extensions/{id}: prefers exact extension
     * number match, then numeric user ID only if that account actually owns an extension.
     *
     * @return array<string, mixed>|null
     */
    private static function findExtensionRow(string $idStr): ?array
    {
        $row = DBHelper::fetchOne(
            "SELECT * FROM sys_users WHERE extension = ? AND extension IS NOT NULL AND extension != '' LIMIT 1",
            [$idStr]
        );
        if ($row) {
            return $row;
        }
        if (ctype_digit($idStr)) {
            $row = DBHelper::fetchOne(
                "SELECT * FROM sys_users WHERE id = ? AND extension IS NOT NULL AND extension != '' LIMIT 1",
                [(int) $idStr]
            );
            if ($row) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Blocks `pbx:write`-only tokens from modifying or deleting administrator accounts
     * via the extensions endpoint (requires wildcard `*` or `users:write`).
     *
     * @param array<string, mixed> $existing
     */
    private static function guardAdminExtensionMutation(array $existing): void
    {
        $userId = (int) ($existing['id'] ?? 0);
        if ($userId <= 0) {
            return;
        }
        $isAdmin = (($existing['role'] ?? '') === 'admin')
            || DBHelper::fetchColumn(
                "SELECT 1 FROM sys_user_roles WHERE user_id = ? AND role_key = 'admin' LIMIT 1",
                [$userId]
            ) !== false;
        if ($isAdmin && !ApiRequestContext::hasScope('users:write')) {
            ApiResponse::error(
                'FORBIDDEN_SCOPE',
                'Modifying an administrator extension requires users:write or wildcard (*) scope.',
                403
            );
        }
    }

    /**
     * Sanitize a meeting row for API v1 output (strips PINs and guest tokens,
     * preserving boolean indicators and public join URL).
     *
     * @param array<string, mixed> $row
     * @param bool $includeInvites
     * @return array<string, mixed>
     */
    private static function sanitizeMeetingRow(array $row, bool $includeInvites = false): array
    {
        $hasPin = trim((string) ($row['pin'] ?? '')) !== '';
        $hasHostPin = trim((string) ($row['host_pin'] ?? '')) !== '';
        $meetingId = (int) ($row['id'] ?? 0);
        $joinUrl = MeetingService::getMeetingUrl((string) ($row['meeting_token'] ?? ''));

        $clean = ResourceNormalizer::sanitizeRow($row);
        $clean['has_pin'] = $hasPin;
        $clean['has_host_pin'] = $hasHostPin;
        $clean['join_url'] = $joinUrl;
        if ($includeInvites && $meetingId > 0) {
            $clean['invites'] = ResourceNormalizer::sanitizeList(MeetingService::getInvites($meetingId));
        }
        return $clean;
    }

    public static function handleExtensions(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction === 'pairing' && $method === 'POST' && $idStr !== null) {
            // The mobile sign-in link and QR of an extension: a key that can set passwords may ask for it.
            ApiRequestContext::requireScope('users:write');
            $res = MobilePairingService::issue($idStr);
            if (!$res['success']) {
                ApiResponse::error('PAIRING_REFUSED', $res['error'], $res['status']);
            }
            ApiResponse::success($res['data']);
        }

        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        if ($method === 'GET' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:read');
            $rows = DBHelper::fetchAll(
                "SELECT id, username, full_name, email, role, extension, extension_type,
                        outbound_group, permission_group_id, boss_secretary_group_id, boss_secretary_role,
                        voicemail_enabled, voicemail_email, voicemail_email_notify,
                        voicemail_attach_audio, vm_on_noanswer, vm_on_busy, vm_on_unavail, vm_always,
                        cid_internal, cid_external, is_active
                 FROM sys_users
                 WHERE extension IS NOT NULL AND extension != ''
                 ORDER BY CAST(extension AS UNSIGNED) ASC, extension ASC"
            );
            ApiResponse::success(ResourceNormalizer::sanitizeList($rows));
        }

        if ($method === 'GET') {
            ApiRequestContext::requireScope('pbx:read');
            $row = self::findExtensionRow((string) $idStr);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Extension not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }

        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['user_id'] = 0;
            if (!isset($body['is_active'])) {
                $body['is_active'] = 1;
            }
            $res = ExtensionService::saveExtension($body);
            $saved = !empty($res['success'])
                ? DBHelper::fetchOne('SELECT * FROM sys_users WHERE id = ?', [DBHelper::lastSavedId()])
                : null;
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null, 201);
        }

        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = self::findExtensionRow($idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Extension not found.', 404);
            }
            self::guardAdminExtensionMutation($existing);
            $payload = ResourceNormalizer::mergeForService('extension', $existing, ApiRequestContext::jsonBody());
            $res = ExtensionService::saveExtension($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM sys_users WHERE id = ?', [(int)$existing['id']]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if ($method === 'DELETE' && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = self::findExtensionRow($idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Extension not found.', 404);
            }
            self::guardAdminExtensionMutation($existing);
            $res = ExtensionService::removeExtension((int)$existing['id'], ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/extensions', 405);
    }

    // ------------------------------------------------------------------ Trunks

    public static function handleTrunks(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($method === 'GET' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $rows = DBHelper::fetchAll('SELECT * FROM pbx_trunks ORDER BY sort_order ASC, id ASC');
            ApiResponse::success(ResourceNormalizer::sanitizeList($rows));
        }

        if ($method === 'GET' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $row = DBHelper::fetchOne('SELECT * FROM pbx_trunks WHERE id = ?', [(int)$idStr]);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Trunk not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }

        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['trunk_id'] = 0;
            $res = TrunkService::saveTrunk($body);
            $saved = !empty($res['success'])
                ? DBHelper::fetchOne('SELECT * FROM pbx_trunks WHERE id = ?', [DBHelper::lastSavedId()])
                : null;
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null, 201);
        }

        if ($method === 'POST' && $subAction === 'toggle') {
            ApiRequestContext::requireScope('pbx:write');
            $res = PBXHelper::toggleStatus('pbx_trunks', (int)$idStr, ApiRequestContext::csrfToken());
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_trunks WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_trunks WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Trunk not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('trunk', $existing, ApiRequestContext::jsonBody());
            $res = TrunkService::saveTrunk($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_trunks WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if ($method === 'DELETE' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = TrunkService::deleteTrunk((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/trunks', 405);
    }

    // ------------------------------------------------------------------ DID Routes

    public static function handleDidRoutes(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($method === 'GET' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            // pbx_dids has no sort_order column (only trunks and outbound routes do); list
            // the routes in the order of the Inbound Routes page.
            $rows = DBHelper::fetchAll('SELECT * FROM pbx_dids ORDER BY did_number ASC, id ASC');
            ApiResponse::success(ResourceNormalizer::sanitizeList($rows));
        }

        if ($method === 'GET' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $row = DBHelper::fetchOne('SELECT * FROM pbx_dids WHERE id = ?', [(int)$idStr]);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Inbound route not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }

        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['route_id'] = 0;
            $res = RouteService::saveDIDRoute($body);
            $saved = !empty($res['success'])
                ? DBHelper::fetchOne('SELECT * FROM pbx_dids WHERE id = ?', [DBHelper::lastSavedId()])
                : null;
            ApiResponse::fromServiceResult($res, $saved, 201);
        }

        if ($method === 'POST' && $subAction === 'toggle') {
            ApiRequestContext::requireScope('pbx:write');
            $res = PBXHelper::toggleStatus('pbx_dids', (int)$idStr, ApiRequestContext::csrfToken());
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_dids WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved);
        }

        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_dids WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Inbound route not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('did_route', $existing, ApiRequestContext::jsonBody());
            $res = RouteService::saveDIDRoute($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_dids WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved);
        }

        if ($method === 'DELETE' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = RouteService::deleteDIDRoute((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/did-routes', 405);
    }

    // ------------------------------------------------------------------ Outbound Routes

    public static function handleOutboundRoutes(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($method === 'GET' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $rows = DBHelper::fetchAll('SELECT * FROM pbx_outbound_routes ORDER BY sort_order ASC, id ASC');
            ApiResponse::success(ResourceNormalizer::sanitizeList($rows));
        }

        if ($method === 'GET' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $row = DBHelper::fetchOne('SELECT * FROM pbx_outbound_routes WHERE id = ?', [(int)$idStr]);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Outbound route not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }

        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $payload = ResourceNormalizer::mergeForService('outbound_route', [], ApiRequestContext::jsonBody());
            $payload['route_id'] = 0;
            $res = RouteService::saveOutboundRoute($payload);
            $saved = !empty($res['success'])
                ? DBHelper::fetchOne('SELECT * FROM pbx_outbound_routes WHERE id = ?', [DBHelper::lastSavedId()])
                : null;
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null, 201);
        }

        if ($method === 'POST' && $subAction === 'toggle') {
            ApiRequestContext::requireScope('pbx:write');
            $res = PBXHelper::toggleStatus('pbx_outbound_routes', (int)$idStr, ApiRequestContext::csrfToken());
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_outbound_routes WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_outbound_routes WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Outbound route not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('outbound_route', $existing, ApiRequestContext::jsonBody());
            $res = RouteService::saveOutboundRoute($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_outbound_routes WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if ($method === 'DELETE' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = RouteService::deleteOutboundRoute((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/outbound-routes', 405);
    }

    // ------------------------------------------------------------------ IVRs

    public static function handleIvrs(string $method, ?string $idStr, ?string $subAction = null, ?string $subId = null): never
    {
        if ($method === 'GET' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $ivrs = DBHelper::fetchAll('SELECT * FROM pbx_ivrs ORDER BY id ASC');
            $entries = DBHelper::fetchAll('SELECT * FROM pbx_ivr_entries ORDER BY ivr_id ASC, digit ASC');
            $byIvr = [];
            foreach ($entries as $e) {
                $byIvr[(int)$e['ivr_id']][] = $e;
            }
            foreach ($ivrs as &$ivr) {
                $ivr['entries'] = $byIvr[(int)$ivr['id']] ?? [];
            }
            unset($ivr);
            ApiResponse::success(ResourceNormalizer::sanitizeList($ivrs));
        }

        if ($method === 'GET' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $ivr = DBHelper::fetchOne('SELECT * FROM pbx_ivrs WHERE id = ?', [(int)$idStr]);
            if (!$ivr) {
                ApiResponse::error('NOT_FOUND', 'IVR menu not found.', 404);
            }
            $ivr['entries'] = DBHelper::fetchAll('SELECT * FROM pbx_ivr_entries WHERE ivr_id = ? ORDER BY digit ASC', [(int)$idStr]);
            ApiResponse::success(ResourceNormalizer::sanitizeRow($ivr));
        }

        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['ivr_id'] = 0;
            $res = IVRService::saveIVR($body);
            $saved = !empty($res['success'])
                ? DBHelper::fetchOne('SELECT * FROM pbx_ivrs WHERE id = ?', [DBHelper::lastSavedId()])
                : null;
            ApiResponse::fromServiceResult($res, $saved, 201);
        }

        if ($method === 'POST' && $subAction === 'entries' && $subId === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['ivr_id'] = (int)$idStr;
            $res = IVRService::saveIVREntry($body);
            ApiResponse::fromServiceResult($res, null, 201);
        }

        if ($method === 'DELETE' && $idStr !== null && $subAction === 'entries' && $subId !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $belongs = DBHelper::fetchColumn(
                'SELECT 1 FROM pbx_ivr_entries WHERE id = ? AND ivr_id = ? LIMIT 1',
                [(int)$subId, (int)$idStr]
            );
            if ($belongs === false) {
                ApiResponse::error('NOT_FOUND', 'IVR entry not found for this IVR.', 404);
            }
            $res = IVRService::deleteIVREntry((int)$subId, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_ivrs WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'IVR menu not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('ivr', $existing, ApiRequestContext::jsonBody());
            $res = IVRService::saveIVR($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_ivrs WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved);
        }

        if ($method === 'DELETE' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = IVRService::deleteIVR((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/ivrs', 405);
    }

    // ------------------------------------------------------------------ Time Conditions & Groups

    public static function handleTimeConditions(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        if ($method === 'GET' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:read');
            $rows = DBHelper::fetchAll('SELECT * FROM pbx_time_conditions ORDER BY id ASC');
            ApiResponse::success(ResourceNormalizer::sanitizeList($rows));
        }

        if ($method === 'GET') {
            ApiRequestContext::requireScope('pbx:read');
            $row = DBHelper::fetchOne('SELECT * FROM pbx_time_conditions WHERE id = ?', [(int)$idStr]);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Time condition not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }

        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['tc_id'] = 0;
            $res = TimeConditionService::saveTimeCondition($body);
            $saved = !empty($res['success'])
                ? DBHelper::fetchOne('SELECT * FROM pbx_time_conditions WHERE id = ?', [DBHelper::lastSavedId()])
                : null;
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null, 201);
        }

        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_time_conditions WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Time condition not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('time_condition', $existing, ApiRequestContext::jsonBody());
            $res = TimeConditionService::saveTimeCondition($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_time_conditions WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if ($method === 'DELETE' && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = TimeConditionService::deleteTimeCondition((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/time-conditions', 405);
    }

    public static function handleTimeGroups(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        if ($method === 'GET' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:read');
            $rows = DBHelper::fetchAll('SELECT * FROM pbx_time_groups ORDER BY id ASC');
            ApiResponse::success(ResourceNormalizer::sanitizeList($rows));
        }

        if ($method === 'GET') {
            ApiRequestContext::requireScope('pbx:read');
            $row = DBHelper::fetchOne('SELECT * FROM pbx_time_groups WHERE id = ?', [(int)$idStr]);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Time group not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }

        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['tg_id'] = 0;
            $res = TimeConditionService::saveTimeGroup($body);
            ApiResponse::fromServiceResult($res, null, 201);
        }

        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_time_groups WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Time group not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('time_group', $existing, ApiRequestContext::jsonBody());
            $res = TimeConditionService::saveTimeGroup($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_time_groups WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if ($method === 'DELETE' && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = TimeConditionService::deleteTimeGroup((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/time-groups', 405);
    }

    // ------------------------------------------------------------------ Ring Groups, Conferences, Boss-Secretary, Dial Permissions

    public static function handleRingGroups(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        if ($method === 'GET' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:read');
            ApiResponse::success(RingGroupService::getRingGroups());
        }
        if ($method === 'GET') {
            ApiRequestContext::requireScope('pbx:read');
            $row = RingGroupService::getRingGroup((int)$idStr);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Ring group not found.', 404);
            }
            ApiResponse::success($row);
        }
        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $payload = ResourceNormalizer::mergeForService('ring_group', [], ApiRequestContext::jsonBody());
            $payload['id'] = 0;
            $res = RingGroupService::saveRingGroup($payload);
            ApiResponse::fromServiceResult($res, null, 201);
        }
        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = RingGroupService::getRingGroup((int)$idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Ring group not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('ring_group', $existing, ApiRequestContext::jsonBody());
            $res = RingGroupService::saveRingGroup($payload);
            ApiResponse::fromServiceResult($res, RingGroupService::getRingGroup((int)$idStr));
        }
        if ($method === 'DELETE' && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = RingGroupService::deleteRingGroup((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/ring-groups', 405);
    }

    public static function handleConferences(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($method === 'GET' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            ApiResponse::success(ResourceNormalizer::sanitizeList(ConferenceService::getConferences()));
        }
        if ($method === 'GET' && $idStr !== null && $subAction === 'members') {
            ApiRequestContext::requireScope('pbx:read');
            $row = ConferenceService::getConference((int)$idStr);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Conference room not found.', 404);
            }
            ApiResponse::success(ConferenceService::getLiveMembers((string)$row['room_number']));
        }
        if ($method === 'GET' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $row = ConferenceService::getConference((int)$idStr);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Conference room not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }
        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['id'] = 0;
            $res = ConferenceService::saveConference($body);
            ApiResponse::fromServiceResult($res, null, 201);
        }
        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = ConferenceService::getConference((int)$idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Conference room not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('conference', $existing, ApiRequestContext::jsonBody());
            $res = ConferenceService::saveConference($payload);
            $saved = ConferenceService::getConference((int)$idStr);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }
        if ($method === 'DELETE' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = ConferenceService::deleteConference((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/conferences', 405);
    }

    public static function handleMeetings(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($method === 'GET' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $status = isset($_GET['status']) && is_string($_GET['status']) && $_GET['status'] !== '' ? $_GET['status'] : null;
            $rows = array_map(
                static fn(array $r): array => self::sanitizeMeetingRow($r, false),
                MeetingService::getMeetings($status)
            );
            ApiResponse::success($rows);
        }
        if ($method === 'GET' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:read');
            $row = MeetingService::getMeeting($idStr);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Meeting not found.', 404);
            }
            ApiResponse::success(self::sanitizeMeetingRow($row, true));
        }
        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['id'] = 0;
            $res = MeetingService::saveMeeting($body, isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
            $saved = null;
            if (!empty($res['success']) && !empty($res['meeting_id'])) {
                $row = MeetingService::getMeeting((int)$res['meeting_id']);
                if ($row) {
                    $saved = self::sanitizeMeetingRow($row, true);
                }
            }
            ApiResponse::fromServiceResult($res, $saved, 201);
        }
        if ($method === 'POST' && $subAction === 'invites') {
            ApiRequestContext::requireScope('pbx:write');
            $existing = MeetingService::getMeeting($idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Meeting not found.', 404);
            }
            $body = ApiRequestContext::jsonBody();
            $res = MeetingService::addInvite(
                (int)$existing['id'],
                (string)($body['email'] ?? ''),
                (string)($body['name'] ?? '')
            );
            $inviteData = null;
            if (!empty($res['success']) && !empty($res['guest_token'])) {
                $inviteData = [
                    'invite_id'   => $res['invite_id'] ?? null,
                    'guest_token' => $res['guest_token'],
                    'join_url'    => MeetingService::getMeetingUrl((string)$res['guest_token']),
                ];
            }
            ApiResponse::fromServiceResult($res, $inviteData, 201);
        }
        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = MeetingService::getMeeting($idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Meeting not found.', 404);
            }
            $payload = array_merge($existing, ApiRequestContext::jsonBody());
            $payload['id'] = (int)$existing['id'];
            $res = MeetingService::saveMeeting($payload, isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
            $row = MeetingService::getMeeting((int)$existing['id']);
            $saved = $row ? self::sanitizeMeetingRow($row, true) : null;
            ApiResponse::fromServiceResult($res, $saved);
        }
        if ($method === 'DELETE' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = MeetingService::getMeeting($idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Meeting not found.', 404);
            }
            $ok = MeetingService::cancelMeeting((int)$existing['id'], isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
            ApiResponse::fromServiceResult(['success' => $ok, 'error' => $ok ? null : 'Failed to cancel meeting'], ['id' => (int)$existing['id'], 'status' => 'cancelled']);
        }
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/meetings', 405);
    }

    public static function handleBossSecretary(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        if ($method === 'GET' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:read');
            ApiResponse::success(BossSecretaryService::getGroups());
        }
        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['id'] = 0;
            $res = BossSecretaryService::saveGroup($body);
            ApiResponse::fromServiceResult($res, null, 201);
        }
        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = BossSecretaryService::getGroup((int)$idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Boss-Secretary group not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('boss_secretary', $existing, ApiRequestContext::jsonBody());
            $res = BossSecretaryService::saveGroup($payload);
            ApiResponse::fromServiceResult($res, BossSecretaryService::getGroup((int)$idStr));
        }
        if ($method === 'DELETE' && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = BossSecretaryService::deleteGroup((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/boss-secretary', 405);
    }

    public static function handleDialPermissions(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        if ($method === 'GET' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:read');
            ApiResponse::success(ResourceNormalizer::sanitizeList(DialPermissionService::getGroups()));
        }
        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['id'] = 0;
            $res = DialPermissionService::saveGroup($body);
            ApiResponse::fromServiceResult($res, null, 201);
        }
        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = DialPermissionService::getGroup((int)$idStr);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Dial permission group not found.', 404);
            }
            $payload = ResourceNormalizer::mergeForService('dial_permission', $existing, ApiRequestContext::jsonBody());
            $res = DialPermissionService::saveGroup($payload);
            $saved = DialPermissionService::getGroup((int)$idStr);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }
        if ($method === 'DELETE' && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = DialPermissionService::deleteGroup((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/dial-permissions', 405);
    }

    public static function handleFeatureCodes(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        if ($method === 'GET') {
            ApiRequestContext::requireScope('pbx:read');
            ApiResponse::success(DBHelper::fetchAll('SELECT * FROM pbx_feature_codes ORDER BY id ASC'));
        }
        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_feature_codes WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Feature code not found.', 404);
            }
            $validRoles = array_column(DBHelper::fetchAll('SELECT role_key FROM sys_roles'), 'role_key');
            $payload = ResourceNormalizer::mergeForService('feature_code', $existing, ApiRequestContext::jsonBody());
            $res = FeatureCodeService::saveFeatureCode($payload, $validRoles);
            ApiResponse::fromServiceResult($res, DBHelper::fetchOne('SELECT * FROM pbx_feature_codes WHERE id = ?', [(int)$idStr]));
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/feature-codes', 405);
    }

    public static function handleHangupActions(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        if ($method === 'GET') {
            ApiRequestContext::requireScope('pbx:read');
            ApiResponse::success(DBHelper::fetchAll('SELECT * FROM pbx_hangup_actions ORDER BY id ASC'));
        }
        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('pbx:write');
            $body = ApiRequestContext::jsonBody();
            $body['hangup_id'] = 0;
            $body['action_id'] = 0;
            $res = HangupActionService::saveHangupAction($body);
            ApiResponse::fromServiceResult($res, null, 201);
        }
        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_hangup_actions WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Hangup action not found.', 404);
            }
            $payload = array_merge($existing, ApiRequestContext::jsonBody());
            $payload['hangup_id'] = (int)$idStr;
            $payload['action_id'] = (int)$idStr;
            $res = HangupActionService::saveHangupAction($payload);
            ApiResponse::fromServiceResult($res, DBHelper::fetchOne('SELECT * FROM pbx_hangup_actions WHERE id = ?', [(int)$idStr]));
        }
        if ($method === 'DELETE' && $idStr !== null) {
            ApiRequestContext::requireScope('pbx:write');
            $res = HangupActionService::deleteHangupAction((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }
        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/hangup-actions', 405);
    }

    // ------------------------------------------------------------------ Queues

    public static function handleQueues(string $method, ?string $idStr, ?string $subAction = null): never
    {
        if ($method === 'GET' && $idStr === 'live' && $subAction === null) {
            ApiRequestContext::requireScope('queues:read');
            $queues = ResourceNormalizer::sanitizeList(DBHelper::fetchAll('SELECT * FROM pbx_queues WHERE is_active = 1 ORDER BY id ASC'));
            $cliRes = AsteriskHelper::execCLI('queue show', true);
            if (empty($cliRes['success'])) {
                ApiResponse::error(
                    'ASTERISK_UNAVAILABLE',
                    trim((string)($cliRes['output'] ?? '')) ?: 'Failed to query Asterisk queues.',
                    502
                );
            }
            $cliRaw = trim((string)($cliRes['output'] ?? ''));
            ApiResponse::success([
                'queues'         => $queues,
                'asterisk_state' => $cliRaw,
            ]);
        }

        if ($method === 'GET' && $idStr === null && $subAction === null) {
            ApiRequestContext::requireScope('queues:read');
            $rows = DBHelper::fetchAll('SELECT * FROM pbx_queues ORDER BY id ASC');
            ApiResponse::success(ResourceNormalizer::sanitizeList($rows));
        }

        if ($method === 'GET' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('queues:read');
            $row = DBHelper::fetchOne('SELECT * FROM pbx_queues WHERE id = ? OR queue_name = ? LIMIT 1', [(int)$idStr, $idStr]);
            if (!$row) {
                ApiResponse::error('NOT_FOUND', 'Queue not found.', 404);
            }
            ApiResponse::success(ResourceNormalizer::sanitizeRow($row));
        }

        if ($method === 'POST' && $idStr === null) {
            ApiRequestContext::requireScope('queues:write');
            $body = ApiRequestContext::jsonBody();
            $body['queue_id'] = 0;
            $res = QueueService::saveQueue($body);
            $saved = !empty($res['success'])
                ? DBHelper::fetchOne('SELECT * FROM pbx_queues WHERE id = ?', [DBHelper::lastSavedId()])
                : null;
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null, 201);
        }

        if ($method === 'POST' && $subAction === 'toggle') {
            ApiRequestContext::requireScope('queues:write');
            $res = QueueService::toggleStatus((int)$idStr, ApiRequestContext::csrfToken());
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_queues WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if (in_array($method, ['PUT', 'PATCH'], true) && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('queues:write');
            $existing = DBHelper::fetchOne('SELECT * FROM pbx_queues WHERE id = ?', [(int)$idStr]);
            if (!$existing) {
                ApiResponse::error('NOT_FOUND', 'Queue not found.', 404);
            }
            $payload = QueueService::editPayload($existing, ApiRequestContext::jsonBody());
            $res = QueueService::saveQueue($payload);
            $saved = DBHelper::fetchOne('SELECT * FROM pbx_queues WHERE id = ?', [(int)$idStr]);
            ApiResponse::fromServiceResult($res, $saved ? ResourceNormalizer::sanitizeRow($saved) : null);
        }

        if ($method === 'DELETE' && $idStr !== null && $subAction === null) {
            ApiRequestContext::requireScope('queues:write');
            $res = QueueService::deleteQueue((int)$idStr, ApiRequestContext::csrfToken());
            ApiResponse::fromServiceResult($res);
        }

        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }

        ApiResponse::error('METHOD_NOT_ALLOWED', 'Unsupported method for /api/v1/queues', 405);
    }

    // ------------------------------------------------------------------ Calls, CDR & Voicemail

    public static function handleCalls(string $method, string $sub, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        if ($sub === 'active' && $method === 'GET') {
            ApiRequestContext::requireScope('calls:read');
            $rawRes = AsteriskHelper::execCLI('core show channels concise', true);
            if (empty($rawRes['success'])) {
                ApiResponse::error(
                    'ASTERISK_UNAVAILABLE',
                    trim((string)($rawRes['output'] ?? '')) ?: 'Failed to query active Asterisk channels.',
                    502
                );
            }
            $raw = (string)($rawRes['output'] ?? '');
            $channels = [];
            foreach (explode("\n", trim($raw)) as $line) {
                $line = trim($line);
                if ($line === '' || !str_contains($line, '!')) {
                    continue;
                }
                $parts = explode('!', $line);
                $channels[] = [
                    'channel'     => $parts[0],
                    'context'     => $parts[1],
                    'extension'   => $parts[2] ?? '',
                    'state'       => $parts[4] ?? '',
                    'application' => $parts[5] ?? '',
                    'caller_id'   => $parts[7] ?? '',
                    'duration'    => (int)($parts[11] ?? 0),
                    'bridged_to'  => $parts[12] ?? '',
                    'uniqueid'    => $parts[13] ?? '',
                ];
            }
            ApiResponse::success($channels);
        }

        if ($sub === 'originate' && $method === 'POST') {
            ApiRequestContext::requireScope('calls:write');
            $body = ApiRequestContext::jsonBody();
            $fromExt = preg_replace('/[^0-9]/', '', (string)($body['from_extension'] ?? ''));
            $toNumber = preg_replace('/[^0-9+*#]/', '', (string)($body['to_number'] ?? ''));
            if ($fromExt === '' || $toNumber === '') {
                ApiResponse::error('VALIDATION_ERROR', 'Both from_extension and to_number are required.', 422);
            }
            $extUser = DBHelper::fetchOne(
                "SELECT outbound_group, permission_group_id FROM sys_users WHERE extension = ? AND is_active = 1 AND extension_type = 'sip' LIMIT 1",
                [$fromExt]
            );
            if (!$extUser) {
                ApiResponse::error('NOT_FOUND', "Active extension '{$fromExt}' not found.", 404);
            }
            $permGroup = max(1, (int)($extUser['permission_group_id'] ?? 1));
            if (!DialPermissionService::isDestinationAllowed($permGroup, $toNumber)) {
                ApiResponse::error('FORBIDDEN', 'Destination is barred by the extension dial permission group.', 403);
            }
            $outboundGrp = max(1, (int)($extUser['outbound_group'] ?? 1));
            $outboundContext = ($outboundGrp > 1) ? "from-internal-web-{$outboundGrp}" : 'from-internal-web';
            // The CLI originate has no caller ID option: the call shows the extension's own
            // caller ID, so the event does not claim another one (a "caller_id" in the body
            // used to be echoed in the webhook without being applied).
            // client_request_id: the same request again within 10 minutes (a retry after a
            // timeout) answers like the first one and places no second call.
            $requestId = mb_substr(trim((string)($body['client_request_id'] ?? '')), 0, 128);
            $keyHash = '';
            $fingerprint = hash('sha256', $fromExt . "\n" . $toNumber);
            if ($requestId !== '') {
                $db = getDB();
                $db->exec('DELETE FROM api_idempotency_keys WHERE created_at < NOW() - INTERVAL 10 MINUTE');
                $tokenRow = ApiRequestContext::tokenRow();
                $keyScope = $tokenRow !== null
                    ? 'token:' . (string)($tokenRow['id'] ?? '')
                    : 'session:' . (int)($_SESSION['user_id'] ?? 0);
                $keyHash = hash('sha256', $keyScope . "\n" . $requestId);
                $claim = $db->prepare('INSERT IGNORE INTO api_idempotency_keys (key_hash) VALUES (?)');
                $claim->execute([$keyHash]);
                if ($claim->rowCount() === 0) {
                    $stPrev = $db->prepare('SELECT response_json FROM api_idempotency_keys WHERE key_hash = ? LIMIT 1');
                    $stPrev->execute([$keyHash]);
                    $prevRow = $stPrev->fetch(PDO::FETCH_ASSOC);
                    if (!$prevRow || $prevRow['response_json'] === null) {
                        ApiResponse::error('REQUEST_IN_PROGRESS', 'A request with this client_request_id is already in progress.', 409);
                    }
                    $data = json_decode((string)$prevRow['response_json'], true);
                    if (!is_array($data)) {
                        ApiResponse::error('REQUEST_IN_PROGRESS', 'A request with this client_request_id is already in progress.', 409);
                    }
                    $storedFp = $data['_fingerprint']
                        ?? (isset($data['from_extension'], $data['to_number'])
                            ? hash('sha256', (string)$data['from_extension'] . "\n" . (string)$data['to_number'])
                            : null);
                    if ($storedFp !== null && !hash_equals((string)$storedFp, $fingerprint)) {
                        ApiResponse::error('IDEMPOTENCY_CONFLICT', 'client_request_id was already used with different request parameters.', 409);
                    }
                    unset($data['_fingerprint']);
                    ApiResponse::success(array_merge($data, ['client_request_id' => $requestId, 'duplicate' => true]));
                }
            }
            $completed = false;
            try {
                $cmd = sprintf('channel originate Local/%s@cc-internal extension %s@%s', $fromExt, $toNumber, $outboundContext);
                $out = AsteriskHelper::execCLI($cmd);
                if (empty($out['success'])) {
                    if ($keyHash !== '') {
                        getDB()->prepare('DELETE FROM api_idempotency_keys WHERE key_hash = ?')->execute([$keyHash]);
                    }
                    $completed = true;
                    ApiResponse::error(
                        'ORIGINATE_FAILED',
                        'Failed to originate call: ' . (trim((string)($out['output'] ?? '')) ?: 'Asterisk CLI error.'),
                        502
                    );
                }
                WebhookService::emit('call.started', [
                    'source'         => 'api_originate',
                    'from_extension' => $fromExt,
                    'to_number'      => $toNumber,
                ]);
                $result = [
                    'from_extension' => $fromExt,
                    'to_number'      => $toNumber,
                    'asterisk_reply' => trim((string)($out['output'] ?? '')),
                ];
                if ($keyHash !== '') {
                    getDB()->prepare('UPDATE api_idempotency_keys SET response_json = ? WHERE key_hash = ?')
                        ->execute([json_encode($result + ['_fingerprint' => $fingerprint]), $keyHash]);
                    $result += ['client_request_id' => $requestId, 'duplicate' => false];
                }
                $completed = true;
                ApiResponse::success($result);
            } finally {
                if (!$completed && $keyHash !== '') {
                    try {
                        getDB()->prepare('DELETE FROM api_idempotency_keys WHERE key_hash = ?')->execute([$keyHash]);
                    } catch (\Throwable $ignore) {
                    }
                }
            }
        }

        if ($sub === 'hangup' && $method === 'POST') {
            ApiRequestContext::requireScope('calls:write');
            $body = ApiRequestContext::jsonBody();
            $channel = trim((string)($body['channel'] ?? ''));
            if ($channel === '' || preg_match('/^(?:PJSIP|SIP|Local|IAX2|DAHDI|ConfBridge|CBAnn|UnicastRTP|AudioSocket|WebSocket)\/[A-Za-z0-9_.@;\/-]{1,120}$/D', $channel) !== 1) {
                ApiResponse::error('VALIDATION_ERROR', 'A valid Asterisk channel identifier (e.g. PJSIP/1001-00000001) is required.', 422);
            }
            $out = AsteriskHelper::execCLI('channel request hangup ' . $channel);
            $reply = trim((string)($out['output'] ?? ''));
            if (empty($out['success'])) {
                if (stripos($reply, 'not a known channel') !== false) {
                    ApiResponse::error('NOT_FOUND', "Active channel '{$channel}' not found.", 404);
                }
                ApiResponse::error(
                    'HANGUP_FAILED',
                    'Failed to hang up channel: ' . ($reply ?: 'Asterisk CLI error.'),
                    502
                );
            }
            ApiResponse::success(['channel' => $channel, 'asterisk_reply' => $reply]);
        }

        ApiResponse::error('NOT_FOUND', "Unknown calls endpoint: /api/v1/calls/{$sub}", 404);
    }

    public static function handleCdr(string $method, ?string $sub = null): never
    {
        if ($sub !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$sub}", 404);
        }
        if ($method !== 'GET') {
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Only GET is supported for /api/v1/cdr', 405);
        }
        ApiRequestContext::requireScope('calls:read');
        $pg = ApiRequestContext::pagination(50, 200);
        $where = '1=1';
        $params = [];

        if (!empty($_GET['date_from'])) {
            $df = trim((string)$_GET['date_from']);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $df)) {
                ApiResponse::error('VALIDATION_ERROR', 'date_from must be in YYYY-MM-DD format.', 422);
            }
            $where .= ' AND calldate >= ?';
            $params[] = $df . ' 00:00:00';
        }
        if (!empty($_GET['date_to'])) {
            $dt = trim((string)$_GET['date_to']);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dt)) {
                ApiResponse::error('VALIDATION_ERROR', 'date_to must be in YYYY-MM-DD format.', 422);
            }
            $where .= ' AND calldate <= ?';
            $params[] = $dt . ' 23:59:59';
        }
        if (!empty($_GET['src'])) {
            $where .= " AND src LIKE ? ESCAPE '\\\\'";
            $params[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)$_GET['src'])) . '%';
        }
        if (!empty($_GET['dst'])) {
            $where .= " AND dst LIKE ? ESCAPE '\\\\'";
            $params[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)$_GET['dst'])) . '%';
        }
        if (!empty($_GET['disposition'])) {
            $where .= ' AND disposition = ?';
            $params[] = trim((string)$_GET['disposition']);
        }

        // after_id: a sync cursor. Rows after that id, oldest first, so a CRM reads every
        // record once by passing the last id it saw (meta.next_after_id).
        $afterId = isset($_GET['after_id']) && ctype_digit((string)$_GET['after_id']) ? (int)$_GET['after_id'] : null;
        if ($afterId !== null) {
            $where .= ' AND id > ?';
            $params[] = $afterId;
        }
        $total = (int)DBHelper::fetchColumn("SELECT COUNT(*) FROM asteriskcdr WHERE {$where}", $params);
        $rows = DBHelper::fetchAll(
            "SELECT id, calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, duration, billsec, disposition, uniqueid, linkedid, userfield AS recordingfile
             FROM asteriskcdr
             WHERE {$where}
             ORDER BY " . ($afterId !== null ? 'id ASC' : 'calldate DESC') . "
             LIMIT {$pg['per_page']}" . ($afterId !== null ? '' : " OFFSET {$pg['offset']}"),
            $params
        );
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['recording_url'] = (string)($r['recordingfile'] ?? '') !== '' ? '/api/v1/recordings/' . $r['id'] : null;
        }
        unset($r);

        ApiResponse::success($rows, [
            'page'     => $pg['page'],
            'per_page' => $pg['per_page'],
            'total'    => $total,
            'next_after_id' => $rows ? (int)max(array_column($rows, 'id')) : $afterId,
        ]);
    }

    /**
     * GET /api/v1/recordings/{id}: the audio of a call record (asteriskcdr id, as in
     * /api/v1/cdr and the call events). By id only; the stored path never comes from the
     * request, and RecordingStorage refuses a path outside the recordings folder.
     */
    public static function handleRecordings(string $method, ?string $sub = null, ?string $subAction = null): never
    {
        if ($subAction !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$subAction}", 404);
        }
        if ($method !== 'GET') {
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Only GET is supported for /api/v1/recordings', 405);
        }
        ApiRequestContext::requireScope('calls:read');
        if ($sub === null || !ctype_digit($sub)) {
            ApiResponse::error('NOT_FOUND', 'Recording id is required: /api/v1/recordings/{id}', 404);
        }
        $path = (string)DBHelper::fetchColumn('SELECT userfield FROM asteriskcdr WHERE id = ?', [(int)$sub]);
        if ($path !== '') {
            writeAuditLog(null, 'cdr', (int)$sub, 'Recording downloaded via API: cdr #' . (int)$sub, 'download', ApiRequestContext::userId());
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (!RecordingStorage::send($path, !empty($_GET['download']) ? 'recording_' . (int)$sub : '')) {
            ApiResponse::error('NOT_FOUND', 'No recording for this call.', 404);
        }
        exit;
    }

    public static function handleVoicemails(string $method, ?string $sub = null): never
    {
        if ($sub !== null) {
            ApiResponse::error('NOT_FOUND', "Sub-resource not found: {$sub}", 404);
        }
        if ($method !== 'GET') {
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Only GET is supported for /api/v1/voicemails', 405);
        }
        ApiRequestContext::requireScope('calls:read');
        require_once dirname(__DIR__, 2) . '/services/VoicemailService.php';
        $ext = preg_replace('/[^0-9]/', '', (string)($_GET['extension'] ?? ''));
        if ($ext === '') {
            ApiResponse::error('VALIDATION_ERROR', 'Query parameter ?extension=<ext> is required.', 422);
        }
        ApiResponse::success([
            'extension' => $ext,
            'messages'  => VoicemailService::getVoicemailMessages($ext),
        ]);
    }
}
