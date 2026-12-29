<?php
/**
 * Voicemail Blast groups domain service (pbx_voicemail_blast_groups).
 *
 * Validates optional internal numbers and ensures all group targets have active
 * voicemail mailboxes before saving. Marks 'voicemail' & 'internal_numbers'
 * for Apply Changes; never calls Asterisk sync directly.
 */

require_once __DIR__ . '/ExtensionGroupHelper.php';

class VoicemailBlastService
{
    /** Returns all voicemail blast groups with optional announcement metadata and decoded member arrays. */
    public static function getGroups(): array
    {
        $rows = getDB()->query(
            "SELECT g.*, a.title AS announcement_title, a.audio_file AS announcement_audio
             FROM pbx_voicemail_blast_groups g
             LEFT JOIN pbx_announcements a ON a.id = g.announcement_id
             ORDER BY g.id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['members'] = self::decodeMembers((string) ($row['members_json'] ?? '[]'));
        }
        unset($row);
        return $rows;
    }

    /** Returns one voicemail blast group by ID or null. */
    public static function getGroup(int $id): ?array
    {
        $stmt = getDB()->prepare("SELECT * FROM pbx_voicemail_blast_groups WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['members'] = self::decodeMembers((string) ($row['members_json'] ?? '[]'));
        return $row;
    }

    /** Returns active SIP users that have voicemail mailboxes enabled. */
    public static function getVoicemailExtensions(): array
    {
        return getDB()->query(
            "SELECT id, extension, full_name
             FROM sys_users
             WHERE is_active = 1 AND extension_type = 'sip' AND voicemail_enabled = 1
                   AND extension IS NOT NULL AND extension <> ''
             ORDER BY CAST(extension AS UNSIGNED) ASC, extension ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Returns active greetings/announcements for optional pre-blast playback. */
    public static function getAnnouncements(): array
    {
        return getDB()->query(
            "SELECT id, title, audio_file
             FROM pbx_announcements
             WHERE is_active = 1
             ORDER BY title ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Decodes JSON members list into clean deduplicated extension numbers. */
    public static function decodeMembers(string $json): array
    {
        return ExtensionGroupHelper::decodeMembers($json);
    }

    /** Normalizes array, JSON array string, or delimiter-separated string of extension numbers. */
    public static function normalizeMembers(mixed $raw): array
    {
        return ExtensionGroupHelper::normalizeMembers($raw);
    }

    /** Creates or updates a voicemail blast group and marks pending sync domains. */
    public static function saveGroup(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $id = (int) ($data['id'] ?? 0);
            $name = trim((string) ($data['name'] ?? ''));
            if ($name === '') {
                throw new \Exception(t('srv_vmblast.err_name'));
            }

            $internal_number = ExtensionGroupHelper::validateOptionalInternalNumber(
                (string) ($data['internal_number'] ?? ''),
                'voicemail_blast',
                $id
            );

            $rawMembers = $data['members'] ?? ($data['members_json'] ?? ($data['members_list'] ?? []));
            $members = self::normalizeMembers($rawMembers);
            if (empty($members)) {
                throw new \Exception(t('srv_vmblast.err_members'));
            }

            $db = getDB();
            $validMailboxes = array_flip($db->query(
                "SELECT extension
                 FROM sys_users
                 WHERE is_active = 1 AND extension_type = 'sip' AND voicemail_enabled = 1
                       AND extension IS NOT NULL AND extension <> ''"
            )->fetchAll(PDO::FETCH_COLUMN));

            foreach ($members as $ext) {
                if (!isset($validMailboxes[$ext])) {
                    throw new \Exception(sprintf(t('srv_vmblast.err_no_mailbox'), $ext));
                }
            }

            $announcement_id = (int) ($data['announcement_id'] ?? 0);
            if ($announcement_id > 0) {
                $chk = $db->prepare("SELECT id FROM pbx_announcements WHERE id = ? AND is_active = 1");
                $chk->execute([$announcement_id]);
                if (!$chk->fetchColumn()) {
                    throw new \Exception(t('srv_vmblast.err_announcement'));
                }
            } else {
                $announcement_id = null;
            }

            $skip_instructions = PBXHelper::boolFlag($data, 'skip_instructions', 0);
            $is_active = PBXHelper::boolFlag($data, 'is_active', 1);
            $membersJson = json_encode($members, JSON_UNESCAPED_UNICODE);
            $is_new = ($id <= 0);

            if ($id > 0) {
                $stmt = $db->prepare(
                    "UPDATE pbx_voicemail_blast_groups
                     SET name = ?, internal_number = ?, members_json = ?, announcement_id = ?,
                         skip_instructions = ?, is_active = ?
                     WHERE id = ?"
                );
                $stmt->execute([
                    $name,
                    $internal_number !== '' ? $internal_number : null,
                    $membersJson,
                    $announcement_id,
                    $skip_instructions,
                    $is_active,
                    $id,
                ]);
            } else {
                $stmt = $db->prepare(
                    "INSERT INTO pbx_voicemail_blast_groups
                     (name, internal_number, members_json, announcement_id, skip_instructions, is_active)
                     VALUES (?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $name,
                    $internal_number !== '' ? $internal_number : null,
                    $membersJson,
                    $announcement_id,
                    $skip_instructions,
                    $is_active,
                ]);
                $id = (int) $db->lastInsertId();
            }

            $label = $internal_number !== '' ? "{$name} ({$internal_number})" : $name;
            $action = $is_new ? 'create' : 'update';
            markPendingSync('voicemail', 'voicemail_blast', $id, $label, $action, $_SESSION['user_id'] ?? null);
            markPendingSync('internal_numbers', 'voicemail_blast', $id, $label, $action, $_SESSION['user_id'] ?? null);

            return t('srv_vmblast.saved');
        });
    }

    /** Toggles is_active and marks 'voicemail' + 'internal_numbers' pending sync. */
    public static function toggleStatus(int $id, string $csrf_token = ''): array
    {
        return ExtensionGroupHelper::toggleGroupStatus(
            'pbx_voicemail_blast_groups',
            $id > 0 ? self::getGroup($id) : null,
            $id,
            'voicemail',
            'voicemail_blast',
            $csrf_token
        );
    }

    /** Deletes a voicemail blast group after checking polymorphic destination references. */
    public static function deleteGroup(int $id, string $csrf_token = ''): array
    {
        return ExtensionGroupHelper::deleteGroupIfUnused(
            'pbx_voicemail_blast_groups',
            static fn (int $gid): ?array => self::getGroup($gid),
            $id,
            'voicemail_blast',
            'voicemail',
            'Voicemail Blast',
            'vmblast.ref_dids',
            'vmblast.ref_destinations',
            'srv_vmblast.err_in_use',
            'srv_vmblast.deleted',
            $csrf_token
        );
    }
}
