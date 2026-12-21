<?php
namespace PBX\Destinations;

/**
 * Destination type 'fax': a fax line (fax users in sys_users).
 * Offered in the destination pickers (DestinationRegistry, /api/destinations.php); the
 * dialplan lines are built by buildDestinationLines() in web/src/sync/DialplanBuilders.php.
 */
class FaxModule implements PBXDestinationInterface {
    public function getKey(): string { return 'fax'; }
    public function getName(): string { return '📠 ' . \t('dest.fax'); }

    public function getOptions(): array {
        $db = \getDB();
        $rows = $db->query(
            "SELECT m.did_extension AS id,
                    CONCAT(m.did_extension, ' - ', COALESCE(NULLIF(m.department_name, ''), u.full_name, m.did_extension),
                           IF(COALESCE(NULLIF(m.notification_email, ''), u.email, '') != '', CONCAT(' [', COALESCE(NULLIF(m.notification_email, ''), u.email), ']'), '')) AS name,
                    0 AS prio
             FROM sys_did_mappings m
             LEFT JOIN sys_users u ON u.id = m.assigned_user_id AND u.is_active = 1 AND u.extension_type = 'fax'
             WHERE m.is_active = 1 AND m.did_extension IS NOT NULL AND m.did_extension != ''
             UNION ALL
             SELECT u.extension AS id,
                    CONCAT(u.extension, ' - ', u.full_name, IF(u.email != '' AND u.email IS NOT NULL, CONCAT(' [', u.email, ']'), '')) AS name,
                    1 AS prio
             FROM sys_users u
             WHERE u.extension_type = 'fax' AND u.is_active = 1 AND u.extension IS NOT NULL AND u.extension != ''
             ORDER BY prio ASC, id ASC"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $byId = [];
        foreach ($rows as $row) {
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '' || isset($byId[$id])) {
                continue;
            }
            $byId[$id] = ['id' => $id, 'name' => (string) $row['name']];
        }
        $list = array_values($byId);
        usort($list, static fn(array $a, array $b): int => strnatcasecmp($a['id'], $b['id']));
        return $list;
    }

    public function resolve($agi, string $destId): array {
        return [
            'type' => 'fax',
            'val' => $destId
        ];
    }
}

DestinationRegistry::register(new FaxModule());
