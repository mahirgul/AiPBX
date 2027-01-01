<?php

class FaxSettingsRepository extends BaseRepository
{
    protected static string $table = 'sys_did_mappings';

    /**
     * What the admin can send from: every active fax number (dedicated fax accounts,
     * shared numbers, and login-less fax units).
     *
     * @return list<array{extension: string, full_name: string}>
     */
    public static function faxNumbersForDropdown(): array
    {
        $rows = static::db()->query(
            "SELECT m.did_extension AS extension,
                    COALESCE(NULLIF(m.department_name, ''), u.full_name, m.did_extension) AS full_name,
                    0 AS prio
             FROM sys_did_mappings m
             LEFT JOIN sys_users u ON u.id = m.assigned_user_id AND u.is_active = 1 AND u.extension_type = 'fax'
             WHERE m.is_active = 1 AND m.did_extension IS NOT NULL AND m.did_extension != ''
             UNION ALL
             SELECT u.extension AS extension, u.full_name AS full_name, 1 AS prio
             FROM sys_users u
             WHERE u.extension_type = 'fax' AND u.is_active = 1 AND u.extension IS NOT NULL AND u.extension != ''
             ORDER BY prio ASC, full_name ASC, extension ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $byExt = [];
        foreach ($rows as $row) {
            $ext = trim((string) ($row['extension'] ?? ''));
            if ($ext === '' || isset($byExt[$ext])) {
                continue;
            }
            $byExt[$ext] = [
                'extension' => $ext,
                'full_name' => (string) ($row['full_name'] ?? $ext),
            ];
        }
        $list = array_values($byExt);
        usort($list, static fn(array $a, array $b): int => strcasecmp($a['full_name'], $b['full_name']) ?: strcmp($a['extension'], $b['extension']));
        return $list;
    }

    /**
     * Resolves an active fax sender number: first an active fax user (by login number,
     * shared membership in pbx_fax_number_users, or assigned_user_id), otherwise an
     * active login-less fax unit in sys_did_mappings.
     *
     * @return array<string, mixed>
     */
    public static function findActiveSenderIdentity(string $number): array
    {
        $number = trim($number);
        if ($number === '') {
            return [];
        }
        $db = static::db();
        $stmt = $db->prepare(
            "SELECT u.full_name, u.extension, u.cid_external, u.permission_group_id, u.outbound_group,
                    u.fax_cover_mode AS user_cover_mode, u.fax_cover_template_id AS user_cover_template_id,
                    m.department_name, m.fax_cover_mode AS mapping_cover_mode, m.fax_cover_template_id AS mapping_cover_template_id
             FROM sys_users u
             LEFT JOIN pbx_fax_number_users f ON f.user_id = u.id
             LEFT JOIN sys_did_mappings m
                 ON (m.id = f.did_mapping_id OR m.assigned_user_id = u.id)
                AND m.is_active = 1
                AND m.did_extension = ?
             WHERE u.extension_type = 'fax'
               AND u.is_active = 1
               AND (u.extension = ? OR m.id IS NOT NULL)
             ORDER BY (u.extension = ?) DESC, u.id ASC
             LIMIT 1"
        );
        $stmt->execute([$number, $number, $number]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $uMode = (string) ($row['user_cover_mode'] ?? 'inherit');
            $uTpl = !empty($row['user_cover_template_id']) ? (int) $row['user_cover_template_id'] : null;
            $mMode = (string) ($row['mapping_cover_mode'] ?? 'inherit');
            $mTpl = !empty($row['mapping_cover_template_id']) ? (int) $row['mapping_cover_template_id'] : null;
            if ($uTpl !== null || $uMode !== 'inherit') {
                $row['fax_cover_mode'] = $uMode;
                $row['fax_cover_template_id'] = $uTpl;
            } else {
                $row['fax_cover_mode'] = $mMode;
                $row['fax_cover_template_id'] = $mTpl;
            }
            // cid_external belongs to the account's login number; a secondary or shared number sends as itself.
            if ((string) ($row['extension'] ?? '') !== $number) {
                $row['cid_external'] = '';
                if (trim((string) ($row['department_name'] ?? '')) !== '') {
                    $row['full_name'] = (string) $row['department_name'];
                }
            }
            return $row;
        }

        $unitStmt = $db->prepare(
            "SELECT department_name AS full_name, did_extension AS extension, '' AS cid_external,
                    NULL AS permission_group_id, NULL AS outbound_group,
                    fax_cover_mode, fax_cover_template_id
             FROM sys_did_mappings
             WHERE did_extension = ? AND is_active = 1
             LIMIT 1"
        );
        $unitStmt->execute([$number]);
        $unitRow = $unitStmt->fetch(PDO::FETCH_ASSOC);
        return is_array($unitRow) ? $unitRow : [];
    }

    /** True when $number belongs to an active local fax account or fax unit. */
    public static function isActiveFaxNumber(string $number): bool
    {
        return self::findActiveSenderIdentity($number) !== [];
    }
}
