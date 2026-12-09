<?php
/**
 * Paging & Intercom groups domain service (pbx_paging_groups).
 *
 * Manages CRUD validation, active extension member selection, destination
 * reference checks, and marks 'paging' / 'internal_numbers' for Apply Changes.
 * Never triggers Asterisk sync or reload directly.
 */

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/internal_numbers.php';
require_once dirname(__DIR__) . '/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';

use PBX\Destinations\DestinationRegistry;

class PagingService
{
    /** Returns all paging groups ordered by ID ascending with decoded member lists. */
    public static function getGroups(): array
    {
        $rows = getDB()->query("SELECT * FROM pbx_paging_groups ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['members'] = self::decodeMembers((string) ($row['members_json'] ?? '[]'));
        }
        unset($row);
        return $rows;
    }

    /** Returns one paging group by ID, or null when not found. */
    public static function getGroup(int $id): ?array
    {
        $stmt = getDB()->prepare("SELECT * FROM pbx_paging_groups WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['members'] = self::decodeMembers((string) ($row['members_json'] ?? '[]'));
        return $row;
    }

    /** Returns active SIP user extensions selectable as paging targets. */
    public static function getAvailableExtensions(): array
    {
        return getDB()->query(
            "SELECT id, extension, full_name
             FROM sys_users
             WHERE is_active = 1 AND extension_type = 'sip' AND extension IS NOT NULL AND extension <> ''
             ORDER BY CAST(extension AS UNSIGNED) ASC, extension ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Decodes JSON members array into a deduplicated list of numeric extension strings. */
    public static function decodeMembers(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        return self::normalizeMembers($decoded);
    }

    /** Normalizes array, JSON string, or delimiter-separated extension list into unique digit strings. */
    public static function normalizeMembers(mixed $raw): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            if ($trimmed[0] === '[') {
                $decoded = json_decode($trimmed, true);
                $items = is_array($decoded) ? $decoded : [];
            } else {
                $items = preg_split('/[\s,;]+/', $trimmed) ?: [];
            }
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return [];
        }

        $out = [];
        foreach ($items as $entry) {
            $ext = preg_replace('/[^0-9]/', '', trim((string) $entry));
            if ($ext !== '') {
                $out[$ext] = $ext;
            }
        }
        return array_values($out);
    }

    /** Creates or updates a paging group and queues dialplan pending sync entries. */
    public static function saveGroup(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $id = (int) ($data['id'] ?? 0);
            $name = trim((string) ($data['name'] ?? ''));
            if ($name === '') {
                throw new \Exception(t('srv_paging.err_name'));
            }

            $rawInternal = trim((string) ($data['internal_number'] ?? ''));
            $internal_number = internalNumberSanitize($rawInternal);
            if ($rawInternal !== '' && $internal_number === '') {
                throw new \Exception(sprintf(t('internal_number.err_length'), $rawInternal));
            }
            if ($internal_number !== '') {
                assertInternalNumberAvailable($internal_number, 'paging', $id);
                internalNumberValidate($internal_number, 'paging', $id);
            }

            $rawMembers = $data['members'] ?? ($data['members_json'] ?? ($data['members_list'] ?? []));
            $members = self::normalizeMembers($rawMembers);
            if (empty($members)) {
                throw new \Exception(t('srv_paging.err_members'));
            }

            $validExts = array_flip(getDB()->query(
                "SELECT extension FROM sys_users
                 WHERE is_active = 1 AND extension_type = 'sip' AND extension IS NOT NULL AND extension <> ''"
            )->fetchAll(PDO::FETCH_COLUMN));
            foreach ($members as $ext) {
                if (!isset($validExts[$ext])) {
                    throw new \Exception(sprintf(t('srv_paging.err_unknown_ext'), $ext));
                }
            }

            $duplex = PBXHelper::boolFlag($data, 'duplex', 0);
            $skip_busy = PBXHelper::boolFlag($data, 'skip_busy', 1);
            $auto_answer = PBXHelper::boolFlag($data, 'auto_answer', 1);
            $beep = PBXHelper::boolFlag($data, 'beep', 1);
            $timeout_sec = max(5, min(300, (int) ($data['timeout_sec'] ?? 30)));
            $is_active = PBXHelper::boolFlag($data, 'is_active', 1);

            $db = getDB();
            $is_new = ($id <= 0);
            $membersJson = json_encode($members, JSON_UNESCAPED_UNICODE);

            if ($id > 0) {
                $stmt = $db->prepare(
                    "UPDATE pbx_paging_groups
                     SET name = ?, internal_number = ?, members_json = ?, duplex = ?, skip_busy = ?,
                         auto_answer = ?, beep = ?, timeout_sec = ?, is_active = ?
                     WHERE id = ?"
                );
                $stmt->execute([
                    $name,
                    $internal_number !== '' ? $internal_number : null,
                    $membersJson,
                    $duplex,
                    $skip_busy,
                    $auto_answer,
                    $beep,
                    $timeout_sec,
                    $is_active,
                    $id,
                ]);
            } else {
                $stmt = $db->prepare(
                    "INSERT INTO pbx_paging_groups
                     (name, internal_number, members_json, duplex, skip_busy, auto_answer, beep, timeout_sec, is_active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $name,
                    $internal_number !== '' ? $internal_number : null,
                    $membersJson,
                    $duplex,
                    $skip_busy,
                    $auto_answer,
                    $beep,
                    $timeout_sec,
                    $is_active,
                ]);
                $id = (int) $db->lastInsertId();
            }

            $label = $internal_number !== '' ? "{$name} ({$internal_number})" : $name;
            $action = $is_new ? 'create' : 'update';
            markPendingSync('paging', 'paging', $id, $label, $action, $_SESSION['user_id'] ?? null);
            markPendingSync('internal_numbers', 'paging', $id, $label, $action, $_SESSION['user_id'] ?? null);

            return t('srv_paging.saved');
        });
    }

    /** Toggles is_active for a paging group and queues pending sync entries. */
    public static function toggleStatus(int $id, string $csrf_token = ''): array
    {
        return PBXHelper::handleAction($csrf_token, function () use ($id) {
            if ($id <= 0) {
                throw new \Exception(t('common.not_found'));
            }
            $row = self::getGroup($id);
            if (!$row) {
                throw new \Exception(t('common.not_found'));
            }
            $newStatus = ((int) $row['is_active'] === 1) ? 0 : 1;
            $stmt = getDB()->prepare("UPDATE pbx_paging_groups SET is_active = ? WHERE id = ?");
            $stmt->execute([$newStatus, $id]);

            $label = !empty($row['internal_number']) ? "{$row['name']} ({$row['internal_number']})" : $row['name'];
            markPendingSync('paging', 'paging', $id, $label, 'update', $_SESSION['user_id'] ?? null);
            markPendingSync('internal_numbers', 'paging', $id, $label, 'update', $_SESSION['user_id'] ?? null);

            $statusText = $newStatus === 1 ? t('common.active') : t('common.passive');
            return sprintf(t('common.status_set_apply'), $statusText);
        });
    }

    /** Deletes a paging group if no DID/IVR/time condition/fallback references it. */
    public static function deleteGroup(int $id, string $csrf_token = ''): array
    {
        return PBXHelper::handleAction($csrf_token, function () use ($id) {
            $db = getDB();
            $refs = [];

            $dids = $db->prepare("SELECT did_number FROM pbx_dids WHERE dest_type = 'paging' AND dest_id = ?");
            $dids->execute([(string) $id]);
            if ($didList = $dids->fetchAll(PDO::FETCH_COLUMN)) {
                $refs[] = t('paging.ref_dids') . ' (' . implode(', ', $didList) . ')';
            }

            $count = DestinationRegistry::usageCount('paging', (string) $id, ['pbx_dids' => null]);
            if ($count > 0) {
                $refs[] = sprintf(t('paging.ref_destinations'), $count);
            }

            if (!empty($refs)) {
                throw new \Exception(sprintf(t('srv_paging.err_in_use'), implode(', ', $refs)));
            }

            $row = self::getGroup($id);
            $label = $row
                ? (!empty($row['internal_number']) ? "{$row['name']} ({$row['internal_number']})" : $row['name'])
                : "Paging #{$id}";

            $del = $db->prepare("DELETE FROM pbx_paging_groups WHERE id = ?");
            $del->execute([$id]);

            markPendingSync('paging', 'paging', $id, $label, 'delete', $_SESSION['user_id'] ?? null);
            markPendingSync('internal_numbers', 'paging', $id, $label, 'delete', $_SESSION['user_id'] ?? null);

            return t('srv_paging.deleted');
        });
    }
}
