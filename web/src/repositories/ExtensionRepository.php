<?php

require_once dirname(__DIR__) . '/asterisk_helper.php';

/**
 * Database access for the Extensions page.
 * Tables: sys_users (extensions are users), pbx_permission_groups, pbx_boss_secretary_groups.
 * Used by ExtensionController.
 */
class ExtensionRepository extends BaseRepository
{
    protected static string $table = 'sys_users';

    public static function allWithExtension(): array
    {
        return static::db()->query(
            "SELECT u.id, u.username, u.full_name, u.email, u.extension, u.sip_password, u.sip_auth_digest, u.sip_send_pai,
                    u.extension_type, u.outbound_group, u.cid_internal, u.cid_external, u.is_active, u.is_device, u.role,
                    u.permission_group_id, u.boss_secretary_group_id, u.boss_secretary_role,
                    u.voicemail_enabled, u.voicemail_pin, u.voicemail_email, u.voicemail_email_notify, u.voicemail_attach_audio,
                    u.vm_on_noanswer, u.vm_on_busy, u.vm_on_unavail, u.vm_always,
                    u.pickup_group, u.pbx_language, u.record_policy, u.dnd_enabled, u.call_forward_number, u.cf_busy_number, u.cf_noanswer_number, u.cf_noanswer_timeout,
                    u.followme_numbers, u.followme_mode, u.followme_ring_time, u.followme_confirm,
                    pg.group_name AS permission_group_name,
                    bsg.group_name AS boss_secretary_group_name
             FROM sys_users u
             LEFT JOIN pbx_permission_groups pg ON u.permission_group_id = pg.id
             LEFT JOIN pbx_boss_secretary_groups bsg ON u.boss_secretary_group_id = bsg.id
             WHERE u.extension IS NOT NULL AND u.extension != '' AND COALESCE(u.extension_type, 'sip') <> 'fax'
             ORDER BY u.extension ASC"
        )->fetchAll();
    }

    public static function livePjsipStatuses(): array
    {
        return AsteriskHelper::getPJSIPStatuses();
    }

    /**
     * Resolve best live PJSIP status for an extension across its endpoints.
     *
     * @param array<string, mixed> $pjsipStatuses
     */
    public static function resolveStatus(string $extension, array $pjsipStatuses): string
    {
        $priority = ['busy' => 3, 'idle' => 2, 'unknown' => 1, 'down' => 0];
        $best = null;
        foreach (['-sip', '-webrtc', '-mob-webrtc'] as $suffix) {
            $cls = AsteriskHelper::classifyStatus($pjsipStatuses[$extension . $suffix] ?? null);
            if ($cls !== null && ($best === null || $priority[$cls] > $priority[$best])) {
                $best = $cls;
            }
        }
        return $best ?? 'unknown';
    }

    /**
     * Badge class and translated label for a resolved extension status.
     *
     * @return array{status: string, badge: string, label: string}
     */
    public static function statusMeta(string $status): array
    {
        return match ($status) {
            'busy' => ['status' => 'busy', 'badge' => 'badge-info', 'label' => t('extensions.status_busy')],
            'idle' => ['status' => 'idle', 'badge' => 'badge-success', 'label' => t('extensions.status_idle')],
            'down' => ['status' => 'down', 'badge' => 'badge-warning', 'label' => t('extensions.status_down')],
            default => ['status' => 'unknown', 'badge' => 'badge-secondary', 'label' => t('extensions.status_unknown')],
        };
    }
}
