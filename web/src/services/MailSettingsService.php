<?php
require_once __DIR__ . '/../file_helper.php';
require_once __DIR__ . '/../priv_helper.php';
require_once __DIR__ . '/../secret_box.php';

/**
 * Admin → E-mail: SMTP relay settings. The portal does not send mail itself:
 * syncPostfix() configures the local Postfix as a relay through aipbx-priv (postfix
 * relay/tls/sasl/postmap, relay-clear), and every mail of AiPBX goes through Postfix.
 * sendTestEmail() follows the test message in the Postfix log (aipbx-priv postfix trace) to report
 * whether the relay accepted it.
 */
class MailSettingsService
{
    const SASL_PASSWD = '/etc/postfix/sasl_passwd';

    /** Seconds the test e-mail waits for postfix to report the delivery result. */
    const TEST_WAIT = 20;

    /**
     * Loads DB mail settings and, when mail_relay_host has never been stored in
     * sys_settings, falls back to reading the live Postfix relayhost.
     *
     * @return array<string, mixed>
     */
    public static function allSettings(): array
    {
        $settings = getDB()->query("SELECT setting_key, setting_value FROM sys_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

        if (!array_key_exists('mail_relay_host', $settings)) {
            $rawRelay = trim((string) shell_exec('postconf -h relayhost 2>/dev/null'));
            if ($rawRelay !== '') {
                if (preg_match('/^(?:\[([^\]]+)\]|([^:]+))(?::(\d+))?$/', $rawRelay, $m)) {
                    $settings['mail_relay_host'] = !empty($m[1]) ? $m[1] : (!empty($m[2]) ? $m[2] : '');
                    if (!empty($m[3]) && (empty($settings['mail_smtp_port']) || $settings['mail_smtp_port'] === '25')) {
                        $settings['mail_smtp_port'] = $m[3];
                    }
                } else {
                    $settings['mail_relay_host'] = trim($rawRelay, '[]');
                }
            }
        }

        $settings += ['mail_relay_host' => ''];
        return $settings;
    }

    /**
     * Inspects local Postfix service state, relayhost, and queue size.
     *
     * @return array{is_running: bool, relayhost: string, queue_summary: string, queue_count: int}
     */
    public static function getPostfixStatus(): array
    {
        exec('systemctl is-active --quiet postfix 2>/dev/null', $unused, $ret);
        $is_running = ($ret === 0);

        $relayhost = trim((string) shell_exec('postconf -h relayhost 2>/dev/null')) ?: '';

        $queue_raw = trim((string) shell_exec('mailq 2>/dev/null | tail -1'));
        $queue_count = 0;
        if (preg_match('/--\s+(\d+)\s+Kbytes\s+in\s+(\d+)\s+Request/i', $queue_raw, $m)) {
            $queue_count = (int) $m[2];
        } elseif (stripos($queue_raw, 'Mail queue is empty') !== false) {
            $queue_count = 0;
        }

        return [
            'is_running' => $is_running,
            'relayhost' => $relayhost,
            'queue_summary' => $queue_raw ?: t('mail.queue_empty'),
            'queue_count' => $queue_count,
        ];
    }

    public static function saveSettings(array $data): array
    {
        if (!verifyCSRFToken($data['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }

        $host = trim($data['mail_relay_host'] ?? '');
        $port = (int)($data['mail_smtp_port'] ?? 25);
        if ($port <= 0 || $port > 65535) {
            $port = 25;
        }
        $security = trim($data['mail_smtp_security'] ?? 'none');
        if (!in_array($security, ['none', 'tls', 'ssl'], true)) {
            $security = 'none';
        }
        $auth = trim($data['mail_smtp_auth'] ?? 'no');
        $auth = ($auth === 'yes') ? 'yes' : 'no';
        $user = trim($data['mail_smtp_user'] ?? '');
        $pass = trim($data['mail_smtp_pass'] ?? '');

        $from_address = trim($data['mail_from_address'] ?? 'no-reply@example.com');
        $from_name = trim($data['mail_from_name'] ?? 'AI PBX');
        $fax_from_address = trim($data['fax_email_from_address'] ?? 'fax@example.com');
        // They go to sendmail as "-f <address>": a space in one added options of its own.
        foreach ([$from_address, $fax_from_address] as $addr) {
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
                return ['success' => false, 'error' => sprintf(t('srv_mail.err_from'), $addr)];
            }
        }
        $fax_from_name = trim($data['fax_email_from_name'] ?? 'AI PBX Fax System');
        $sync_postfix = !empty($data['mail_sync_postfix']) ? 'yes' : 'no';

        $db = getDB();
        $settings = [
            'mail_relay_host' => $host,
            'mail_smtp_port' => (string)$port,
            'mail_smtp_security' => $security,
            'mail_smtp_auth' => $auth,
            'mail_smtp_user' => $user,
            'mail_from_address' => $from_address,
            'mail_from_name' => $from_name,
            'portal_email_from_address' => $from_address,
            'portal_email_from_name' => $from_name,
            'fax_email_from_address' => $fax_from_address,
            'fax_email_from_name' => $fax_from_name,
            'mail_sync_postfix' => $sync_postfix,
        ];

        // Only update password if not blank (stored encrypted via SecretBox)
        if ($pass !== '') {
            $settings['mail_smtp_pass'] = SecretBox::encrypt($pass);
        }

        $stmt = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($settings as $k => $v) {
            $stmt->execute([$k, $v]);
        }
        resetSystemSettingsCache();

        // Postfix system sync
        $postfix_msg = '';
        if ($sync_postfix === 'yes') {
            $current_pass = $pass;
            if ($current_pass === '') {
                $rawPass = (string)getSystemSetting('mail_smtp_pass', '');
                $decPass = SecretBox::decrypt($rawPass);
                $current_pass = $decPass !== '' ? $decPass : $rawPass;
            }
            $postfix_res = self::syncPostfix($host, $port, $security, $auth, $user, $current_pass);
            if (!$postfix_res['success']) {
                $postfix_msg = ' (' . sprintf(t('srv_mail.warn_postfix'), $postfix_res['error']) . ')';
            }
        }

        writeAuditLog(null, 'mail_settings', 'general', 'E-mail & mail relay settings updated', 'update', $_SESSION['user_id'] ?? null);

        return ['success' => true, 'message' => t('srv_mail.saved') . $postfix_msg];
    }

    public static function syncPostfix(string $host, int $port, string $security, string $auth, string $user, string $pass): array
    {
        // The Postfix settings are written as root through PrivHelper (the
        // aipbx-priv `postfix` subcommands); every step is a fixed postconf operation.
        if (empty($host)) {
            PrivHelper::run(['postfix', 'relay-clear']);
            PrivHelper::run(['service', 'reload', 'postfix']);
            return ['success' => true];
        }

        // The host goes into the sasl_passwd line and the relayhost value —
        // spaces, line breaks, square brackets etc. would break the syntax of both files.
        if (!preg_match('/^[A-Za-z0-9.:_-]{1,253}$/', $host)) {
            return ['success' => false, 'error' => sprintf(t('srv_mail.err_host'), $host)];
        }

        $relay_spec = '[' . $host . ']:' . $port;
        $saslInput = null;
        $steps = [
            ['postfix', 'relay', $host, (string) $port],
            ['postfix', 'tls', $security === 'ssl' ? 'wrapper' : ($security === 'tls' ? 'may' : 'none')],
        ];

        if ($auth === 'yes' && !empty($user)) {
            // sasl_passwd is line-based: a value with a line break could add a
            // new entry to the file.
            if (preg_match('/[\x00-\x1f\x7f]/', $user . $pass)) {
                return ['success' => false, 'error' => t('srv_mail.err_ctrl')];
            }
            $steps[] = ['postfix', 'sasl', 'on'];
            if (!empty($pass)) {
                // The helper validates this exact stdin snapshot; no shared staging path.
                $saslInput = $relay_spec . ' ' . $user . ':' . $pass . "\n";
                $steps[] = ['postfix', 'postmap'];
            }
        } else {
            $steps[] = ['postfix', 'sasl', 'off'];
        }
        $steps[] = ['service', 'reload', 'postfix'];

        foreach ($steps as $step) {
            $res = PrivHelper::run($step, $step === ['postfix', 'postmap'] ? $saslInput : null);
            if (!$res['success']) {
                return ['success' => false, 'error' => $res['output']];
            }
        }

        return ['success' => true];
    }

    public static function sendTestEmail(string $toEmail): array
    {
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => t('srv_mail.err_to')];
        }

        [$fromAddress, $fromName] = MailTemplateService::sender('portal');
        // The test mail uses the "test" template, so it also shows how mails look.
        $token = 'aipbx-test-' . bin2hex(random_bytes(8));
        $res = MailTemplateService::send('test', $toEmail, MailTemplateService::languageFor($toEmail), [
            'date' => formatDateTime(null, true),
            'from_name' => $fromName,
            'from_address' => $fromAddress,
            'to' => $toEmail,
            'host' => gethostname() ?: 'voice',
        ], [], [], 'portal', ['Message-ID' => '<' . $token . '@' . (gethostname() ?: 'aipbx') . '>']);
        $mailOk = $res['success'];

        if ($mailOk) {
            return self::waitForDelivery($token, $toEmail);
        }

        return ['success' => false, 'error' => $res['error'] ?? t('srv_mail.err_unknown')];
    }

    /**
     * mail() only hands the message to postfix; whether the relay accepted it
     * is known seconds later. Follows the message in the postfix log (via
     * aipbx-priv) so the admin sees the relay's own answer, e.g. "535
     * authentication failed" or "Sender address rejected".
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    private static function waitForDelivery(string $token, string $toEmail): array
    {
        $deadline = microtime(true) + self::TEST_WAIT;
        $lines = '';
        do {
            usleep(1000000);
            $res = PrivHelper::run(['postfix', 'trace', $token]);
            $lines = trim($res['output']);
            if (preg_match('/status=(sent|bounced|deferred|expired)\b(.*)$/m', $lines, $m)) {
                $detail = trim($m[2]);
                if ($m[1] === 'sent') {
                    return ['success' => true, 'message' => sprintf(t('srv_mail.test_delivered'), $toEmail, $detail)];
                }
                return ['success' => false, 'error' => sprintf(t('srv_mail.test_failed'), $detail)];
            }
        } while (microtime(true) < $deadline);

        // Still in progress (slow relay) or the log is not readable.
        $hint = $lines !== '' ? ' ' . $lines : '';
        return ['success' => true, 'message' => sprintf(t('srv_mail.test_sent'), $toEmail) . $hint];
    }
}
