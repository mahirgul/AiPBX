<?php
/**
 * Paging & Intercom groups domain service (pbx_paging_groups).
 *
 * Manages CRUD validation, active extension member selection, destination
 * reference checks, and marks 'paging' / 'internal_numbers' for Apply Changes.
 * Never triggers Asterisk sync or reload directly.
 */

require_once __DIR__ . '/ExtensionGroupHelper.php';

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
        return ExtensionGroupHelper::decodeMembers($json);
    }

    /** Normalizes array, JSON string, or delimiter-separated extension list into unique digit strings. */
    public static function normalizeMembers(mixed $raw): array
    {
        return ExtensionGroupHelper::normalizeMembers($raw);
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

            $internal_number = ExtensionGroupHelper::validateOptionalInternalNumber(
                (string) ($data['internal_number'] ?? ''),
                'paging',
                $id
            );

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
        return ExtensionGroupHelper::toggleGroupStatus(
            'pbx_paging_groups',
            $id > 0 ? self::getGroup($id) : null,
            $id,
            'paging',
            'paging',
            $csrf_token
        );
    }

    /** Deletes a paging group if no DID/IVR/time condition/fallback references it. */
    public static function deleteGroup(int $id, string $csrf_token = ''): array
    {
        return ExtensionGroupHelper::deleteGroupIfUnused(
            'pbx_paging_groups',
            static fn (int $gid): ?array => self::getGroup($gid),
            $id,
            'paging',
            'paging',
            'Paging',
            'paging.ref_dids',
            'paging.ref_destinations',
            'srv_paging.err_in_use',
            'srv_paging.deleted',
            $csrf_token
        );
    }
}
