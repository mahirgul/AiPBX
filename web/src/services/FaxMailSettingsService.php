<?php
/**
 * Fax mail settings service
 */
require_once __DIR__ . '/../asterisk_sync.php';
require_once __DIR__ . '/FaxSendService.php';

class FaxMailSettingsService {
    public static function saveSettings(array $data): array
    {
        if (!verifyCSRFToken($data['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }

        $fax_from = trim($data['fax_email_from_address'] ?? 'fax@example.com');
        if ($fax_from !== '' && filter_var($fax_from, FILTER_VALIDATE_EMAIL) === false) {
            return ['success' => false, 'error' => sprintf(t('srv_mail.err_from'), $fax_from)];
        }

        $fax_settings = [
            'fax_email_from_address' => $fax_from,
            'fax_email_from_name'    => trim($data['fax_email_from_name'] ?? 'AI PBX Fax System'),
            'fax_email_rx_enabled'   => trim($data['fax_email_rx_enabled'] ?? 'yes'),
            'fax_email_rx_attach_pdf' => trim($data['fax_email_rx_attach_pdf'] ?? 'yes'),
            'fax_email_tx_enabled'   => trim($data['fax_email_tx_enabled'] ?? 'yes'),
            'fax_retention_days'     => trim($data['fax_retention_days'] ?? '60'),
            // Both go into the dialplan: stored as they will be used.
            'fax_header_info'        => mb_substr(dialplanText($data['fax_header_info'] ?? 'AI PBX Fax Server'), 0, 50),
            'fax_local_station_id'   => mb_substr(dialplanText($data['fax_local_station_id'] ?? 'AiPBX'), 0, 20),
            'fax_max_retries'        => trim($data['fax_max_retries'] ?? '3'),
            'fax_retry_time'         => trim($data['fax_retry_time'] ?? '60'),
            'fax_wait_time'          => trim($data['fax_wait_time'] ?? '30'),
            'fax_send_limit_per_hour' => (string) max(0, (int) ($data['fax_send_limit_per_hour'] ?? FaxSendService::DEFAULT_LIMIT_PER_HOUR)),
        ];

        $db = getDB();
        $stmt = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($fax_settings as $k => $v) {
            $stmt->execute([$k, $v]);
        }
        resetSystemSettingsCache();

        // Most other fields (mail settings, retry/wait times) really do not
        // affect the Asterisk config — fax_send.php/the scripts read
        // sys_settings live every time. BUT fax_header_info +
        // fax_local_station_id are the exception: SyncDialplan.php embeds them
        // in the static extensions_general.conf (FAXOPT(headerinfo)/
        // FAXOPT(localstationid)) — since these two fields did NOT CALL
        // markPendingSync(), the saved value never reached Asterisk and never
        // showed up in the "Apply" list either (found in the 2026-08-31 audit,
        // noticed through the user's TSID/header change request).
        markPendingSync('general_dialplan', 'system_setting', 'fax', 'Fax header / TSID settings', 'update', $_SESSION['user_id'] ?? null);
        writeAuditLog(null, 'fax_mail_settings', 'general', 'Fax mail settings updated', 'update', $_SESSION['user_id'] ?? null);

        return ['success' => true, 'message' => t('srv_fax.settings_saved')];
    }
}
