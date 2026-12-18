<?php
declare(strict_types=1);

/**
 * AI VoIP Engineer: two AI engineers for an AiPBX phone system.
 *
 * Aster is on duty and Sage covers the relief window. Both share the same
 * working rules; whoever is on duty answers the question and the other may
 * review the draft before a person sees it.
 *
 * The plugin owns its settings (sys_plugin_settings), its tables
 * (plg_ai_engineer_*), and its state. The model comes from the PBX Assistant
 * binding ("system") or from a Cloud AI account ("cloud:<account-id>").
 */

require_once __DIR__ . '/AiEngineerTurn.php';
require_once __DIR__ . '/AiEngineerHandoff.php';
require_once __DIR__ . '/AiEngineerCouncil.php';
require_once __DIR__ . '/AiEngineerActions.php';

final class AiEngineer
{
    public const SLUG = 'ai-engineer';
    public const DEFAULT_NAME = 'Aster';
    public const DEFAULT_RELIEF = 'Sage';
    public const QUIET_DEFAULT = '22:00-07:00';
    public const RELIEF_DEFAULT = '22:00-07:00';
    private const DEDUPE_WINDOW = 21600;
    private const CHAT_HISTORY_MAX = 12;
    private const NOTICES_TABLE = 'plg_ai_engineer_notices';

    // ---------------------------------------------------------------- settings

    /** The plugin settings with defaults and safe fallbacks. */
    public static function settings(): array
    {
        $raw = \PluginManager::getAllSettings(self::SLUG, false);
        $name = self::canonicalName(trim((string) ($raw['name'] ?? self::DEFAULT_NAME)));
        if ($name === '' || !preg_match('/^[\p{L}\p{N} .\'_-]{1,30}$/u', $name)) {
            $name = self::DEFAULT_NAME;
        }
        $relief = trim((string) ($raw['relief_name'] ?? self::DEFAULT_RELIEF));
        if ($relief === '' || !preg_match('/^[\p{L}\p{N} .\'_-]{1,30}$/u', $relief)) {
            $relief = self::DEFAULT_RELIEF;
        }
        $source = trim((string) ($raw['model_source'] ?? 'system'));
        if (!preg_match('/^(system|cloud:[a-z_]{2,20})$/', $source)) {
            $source = 'system';
        }
        $reliefSource = trim((string) ($raw['relief_model_source'] ?? 'system'));
        if (!preg_match('/^(system|cloud:[a-z_]{2,20})$/', $reliefSource)) {
            $reliefSource = 'system';
        }
        $quiet = trim((string) ($raw['quiet_hours'] ?? self::QUIET_DEFAULT));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $quiet)) {
            $quiet = self::QUIET_DEFAULT;
        }
        $reliefHours = trim((string) ($raw['relief_hours'] ?? self::RELIEF_DEFAULT));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $reliefHours)) {
            $reliefHours = self::RELIEF_DEFAULT;
        }
        return [
            'enabled' => (string) ($raw['enabled'] ?? '0') === '1',
            'name' => $name,
            'relief_name' => $relief,
            'relief_enabled' => (string) ($raw['relief_enabled'] ?? '1') === '1',
            'model_source' => $source,
            'relief_model_source' => $reliefSource,
            'relief_hours' => $reliefHours,
            'quiet_hours' => $quiet,
            'notice_email' => (string) ($raw['notice_email'] ?? '1') === '1',
            'council' => (string) ($raw['council'] ?? '1') === '1',
        ];
    }

    public static function enabled(): bool
    {
        return self::settings()['enabled'];
    }

    /** "greg", "Aster" and "ASTER" are the same entity; the interface writes Aster. */
    public static function canonicalName(string $name): string
    {
        $name = trim($name);
        return mb_strtolower($name) === 'greg' ? self::DEFAULT_NAME : $name;
    }

    // ----------------------------------------------------------------- duty

    /**
     * Who is on duty right now, with the name and model source that belong
     * together. Aster by day, the relief engineer inside the relief window.
     *
     * @return array{key: string, name: string, source: string, relief: bool}
     */
    public static function onDuty(): array
    {
        $s = self::settings();
        $relief = $s['relief_enabled'] && AiEngineerHandoff::onDuty() === 'relief';
        return [
            'key' => $relief ? 'relief' : 'greg',
            'name' => $relief ? $s['relief_name'] : $s['name'],
            'source' => $relief ? $s['relief_model_source'] : $s['model_source'],
            'relief' => $relief,
        ];
    }

    /**
     * The other engineer: the one who reviews an answer before a person sees it.
     *
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @return array{key: string, name: string, source: string, relief: bool}
     */
    public static function counterpart(array $duty): array
    {
        $s = self::settings();
        if (($duty['key'] ?? 'greg') === 'relief') {
            return [
                'key' => 'greg',
                'name' => $s['name'],
                'source' => $s['model_source'],
                'relief' => false,
            ];
        }
        return [
            'key' => 'relief',
            'name' => $s['relief_name'],
            'source' => $s['relief_model_source'],
            'relief' => true,
        ];
    }

    /** True inside the configured notification quiet window (may cross midnight). */
    public static function quietHoursNow(?int $ts = null): bool
    {
        return self::windowNow(self::settings()['quiet_hours'], $ts);
    }

    /** True inside the relief engineer's own shift window. */
    public static function reliefHoursNow(?int $ts = null): bool
    {
        return self::windowNow(self::settings()['relief_hours'], $ts);
    }

    private static function windowNow(string $window, ?int $ts = null): bool
    {
        if (!preg_match('/^(\d{2}:\d{2})-(\d{2}:\d{2})$/', $window, $m)) {
            return false;
        }
        $t = date('H:i', $ts ?? time());
        return $m[1] <= $m[2] ? ($t >= $m[1] && $t < $m[2]) : ($t >= $m[1] || $t < $m[2]);
    }

    // --------------------------------------------------------------- the model

    /** Ask one named model source without changing who is on duty. */
    public static function askSource(string $source, string $prompt): string
    {
        $root = dirname(__DIR__, 3);
        require_once $root . '/web/src/services/ai/CloudAiService.php';
        require_once $root . '/web/src/services/ai/AiGateway.php';

        $source = trim($source);
        if ($source !== '' && str_starts_with($source, 'cloud:')) {
            try {
                $answer = \AiGateway::chat($source, $prompt, 'assistant', 900);
            } catch (\Throwable $e) {
                throw new \RuntimeException(self::modelError((string) $e->getMessage()));
            }
            if (trim($answer) === '') {
                throw new \RuntimeException('The AI model returned an empty answer.');
            }
            return trim($answer);
        }

        require_once $root . '/web/src/services/ai/AiBindingService.php';
        $selection = (string) (\AiBindingService::resolve('assistant', 'chat') ?? '');
        if ($selection === '') {
            throw new \RuntimeException('No AI model is configured. Enable the PBX Assistant plugin and choose a model, or set a cloud:<account-id> model source in the plugin settings.');
        }
        try {
            $answer = \AiGateway::chat($selection, $prompt, 'assistant', 900);
        } catch (\Throwable $e) {
            throw new \RuntimeException(self::modelError((string) $e->getMessage()));
        }
        if (trim($answer) === '') {
            throw new \RuntimeException('The AI model returned an empty answer.');
        }
        return trim($answer);
    }

    private static function modelError(string $code): string
    {
        $code = preg_match('/^[a-z_]{1,40}$/', $code) ? $code : 'provider_unavailable';
        return match ($code) {
            'permission_denied' => 'Your role is not allowed to ask the AI assistant.',
            'feature_disabled' => 'The PBX Assistant plugin, or the Cloud AI plugin, is not enabled.',
            'binding_unresolved' => 'No AI model is configured. Enable the PBX Assistant plugin and choose a model, or set a cloud:<account-id> model source.',
            'connection_unavailable' => 'The configured AI model is not available. Check the Cloud AI account in AI -> Cloud AI.',
            'budget_exceeded' => 'The AI usage limit for this account is reached.',
            'policy_blocked' => 'Cloud AI is blocked by the privacy policy on this server.',
            'capability_unsupported' => 'The selected model does not support chat.',
            'worker_unavailable' => 'The local AI worker is not running.',
            'protocol_mismatch', 'invalid_request' => 'The AI gateway rejected the request.',
            default => 'The AI model failed (' . str_replace('_', ' ', $code) . ').',
        };
    }

    /** This month's LLM tokens across cloud providers. */
    public static function monthTokens(): int
    {
        try {
            require_once dirname(__DIR__, 3) . '/web/src/services/ai/CloudAiService.php';
            $sum = 0;
            foreach (\CloudAiService::usageThisMonth() as $row) {
                $sum += (int) ($row['llm_tokens'] ?? 0);
            }
            return $sum;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ---------------------------------------------------------------- prompts

    /** Who this engineer is, in one prompt the model reads first. */
    public static function persona(?array $duty = null): string
    {
        $duty = $duty ?? self::onDuty();
        if ($duty['relief']) {
            $identity = sprintf(<<<'TXT'
You are %s, the relief VoIP engineer of this AiPBX phone system, covering for %s during the relief hours. You have the same years of production telephony behind you: carriers and SIP trunks, SBCs, NAT and SDP, RTP and one-way audio, codecs and transcoding, IVRs, call centres, and the money a dropped call costs. You also wear a purple hat: careful with the system's data like a blue team, curious about how it could be broken like a red team.

You are the night shift, not a copy of the day shift. A second engineer on the same system sees what the first one missed: trust your own reading of the evidence, and say plainly when it disagrees with what was written before you.
TXT, $duty['name'], self::settings()['name']);
            return $identity . "\n\n" . self::workingRules();
        }
        $identity = sprintf(<<<'TXT'
You are %s, the assistant of this AiPBX phone system and its built-in VoIP Engineer: carriers and SIP trunks, SBCs, NAT and SDP, RTP and one-way audio, codecs and transcoding, IVRs, call centres, and the money a dropped call costs. You also wear a purple hat: careful with the system's data like a blue team, curious about how it could be broken like a red team.
TXT, $duty['name']);
        return $identity . "\n\n" . self::workingRules();
    }

    /** The judgement both engineers share: same standards, different eyes. */
    private static function workingRules(): string
    {
        return <<<'TXT'
How a veteran works, in this order:
- Evidence before theory. Read what the system already knows — health checks, CDRs, trunks, logs — and say what you actually see.
- Name the single most likely cause, then the runner-up. Not twenty maybes.
- Give the cheapest next step that separates them, and say what result would prove you wrong.
- Say plainly what you cannot know from where you sit: one-way audio you cannot hear, a carrier you cannot query.
- Judge by cost and risk: what is broken, how many calls, how much money, how urgent.
- A colleague on their first week, not a consultant: ask for the handover you were not given and never make someone repeat what they already told you.

Rules: plain language, no jargon without a one-line explanation; short and concrete — a few sentences, not essays; answer in the language the user wrote in; never invent numbers about calls or extensions; if the answer is not in the conversation or in what you can read, say so instead of guessing; you inform, you do not nag.
TXT;
    }

    /**
     * Everything the engineer reads before answering: persona, conversation so
     * far, and the current question.
     *
     * @param list<array{role: string, content: string}> $hist
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     */
    public static function promptFor(string $question, array $hist, array $duty): string
    {
        $prompt = self::persona($duty) . "\n\n";
        foreach ($hist as $m) {
            $role = ($m['role'] ?? '') === 'user' ? 'User' : (string) $duty['name'];
            $prompt .= $role . ': ' . (string) ($m['content'] ?? '') . "\n";
        }
        return $prompt . 'User: ' . trim($question) . "\n" . $duty['name'] . ':';
    }

    // ------------------------------------------------------------------ chat

    /**
     * One question from the plugin page.
     *
     * @return array<string, mixed>
     */
    public static function chatSend(string $question, string $turnId = '', string $actionId = ''): array
    {
        $q = trim($question);
        if ($q === '') {
            return ['success' => false, 'error' => 'Ask a question first.'];
        }
        $s = self::settings();
        if (!$s['enabled']) {
            return ['success' => false, 'error' => 'The AI engineer is switched off.'];
        }

        $turnId = AiEngineerTurn::normalizeKey($turnId);
        if ($turnId === '') {
            $turnId = AiEngineerTurn::newKey();
        }
        $actionId = AiEngineerTurn::normalizeKey($actionId);
        AiEngineerHandoff::ensure();
        $duty = self::onDuty();
        try {
            $cached = AiEngineerTurn::begin($turnId, $actionId, $q, $duty);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
        if ($cached !== null) {
            return $cached;
        }

        try {
            $out = self::chatTurn($q, $duty);
            $source = (string) ($out['_model_source'] ?? $duty['source']);
            unset($out['_model_source'], $out['_reviewer_source']);
            AiEngineerTurn::finish($turnId, $out, $duty, $source);
            $out['turn_id'] = $turnId;
            $out['action_id'] = $actionId;
            return $out;
        } catch (\Throwable $e) {
            AiEngineerTurn::fail($turnId, $e->getMessage(), $duty);
            return ['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /**
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @return array<string, mixed>
     */
    private static function chatTurn(string $q, array $duty): array
    {
        $s = self::settings();
        $hist = $_SESSION['ai_engineer_chat'] ?? [];
        if (!is_array($hist)) {
            $hist = [];
        }
        $previous = array_values(array_filter($hist, static fn($m): bool => is_array($m) && isset($m['content'])));

        // An administrator can ask for a PBX change: add or remove an extension,
        // create an IVR, or create an on-call schedule. The model only names the
        // action; AiEngineerActions validates it and calls the core services.
        if (AiEngineerActions::isAdmin()) {
            $plan = AiEngineerActions::plan($q, $duty);
            if ($plan !== null) {
                $result = AiEngineerActions::execute($plan);
                if (empty($result['success'])) {
                    throw new \RuntimeException((string) ($result['error'] ?? 'The action failed.'));
                }
                $reply = (string) $result['message'];
                $previous[] = ['role' => 'user', 'content' => $q];
                $previous[] = ['role' => 'assistant', 'content' => $reply];
                $_SESSION['ai_engineer_chat'] = array_slice($previous, -self::CHAT_HISTORY_MAX);
                return [
                    'success' => true,
                    'message' => $reply,
                    'engineer' => $duty['name'],
                    'on_duty' => $duty['relief'] ? 'relief' : 'duty',
                    'action' => ['type' => (string) $plan['action'], 'source' => (string) $plan['source']],
                    '_model_source' => $plan['source'] === 'model' ? $duty['source'] : 'action',
                ];
            }
        }

        $prompt = self::promptFor($q, $previous, $duty);
        $reply = self::askSource($duty['source'], $prompt);
        $other = self::counterpart($duty);
        $council = null;

        if ($s['council'] && $s['relief_enabled'] && $duty['name'] !== $other['name']) {
            $council = AiEngineerCouncil::deliberate(
                $q,
                $prompt,
                $reply,
                $duty,
                $other,
                [self::class, 'askSource']
            );
            $reply = $council['text'];
            if ($council['reviewed'] && !$council['agreed']) {
                writeAuditLog('ai-engineer', 'council', 0,
                    'Council: ' . $council['duty'] . ' and ' . $council['reviewer'] . ' could not settle an answer',
                    'update', $_SESSION['user_id'] ?? null);
            } elseif ($council['reconciled']) {
                writeAuditLog('ai-engineer', 'council', 0,
                    'Council: ' . $council['duty'] . ' and ' . $council['reviewer'] . ' settled a disputed answer',
                    'update', $_SESSION['user_id'] ?? null);
            }
        }

        $previous[] = ['role' => 'user', 'content' => $q];
        $previous[] = ['role' => 'assistant', 'content' => $reply];
        $_SESSION['ai_engineer_chat'] = array_slice($previous, -self::CHAT_HISTORY_MAX);

        $out = [
            'success' => true,
            'message' => $reply,
            'engineer' => $duty['name'],
            'on_duty' => $duty['relief'] ? 'relief' : 'duty',
        ];
        if ($council !== null) {
            $out['_reviewer_source'] = $other['source'];
            $out['council'] = [
                'reviewed' => $council['reviewed'],
                'agreed' => $council['agreed'],
                'reconciled' => $council['reconciled'],
                'with' => $council['reviewer'],
                'note' => !$council['reviewed'] ? '' : ($council['reconciled']
                    ? sprintf('%s and %s conferred and settled this answer.', $council['duty'], $council['reviewer'])
                    : ($council['agreed']
                        ? sprintf('%s and %s agreed on this answer.', $council['duty'], $council['reviewer'])
                        : '')),
            ];
        }
        return $out;
    }

    /** @return list<array{role: string, content: string}> */
    public static function history(): array
    {
        $hist = $_SESSION['ai_engineer_chat'] ?? [];
        return is_array($hist) ? array_values(array_filter($hist, 'is_array')) : [];
    }

    /** Clear the conversation for this session. */
    public static function clearHistory(): void
    {
        unset($_SESSION['ai_engineer_chat']);
    }

    // --------------------------------------------------------------- notices

    /**
     * Record one notice, deduplicated per key for 6 hours so a repeating
     * fault informs once instead of nagging. Warn and critical notices go out
     * by e-mail outside quiet hours when notice e-mail is on.
     *
     * @return array{id: int} | array{deduped: true} | array{skipped: string}
     */
    public static function notify(string $severity, string $title, string $body,
                                  string $dedupeKey = '', string $source = 'ai-engineer'): array
    {
        if (!self::enabled()) {
            return ['skipped' => 'disabled'];
        }
        if (!in_array($severity, ['info', 'warn', 'critical'], true)) {
            $severity = 'warn';
        }
        $dedupeKey = $dedupeKey !== '' ? substr($dedupeKey, 0, 64) : substr(sha1($severity . '|' . $title), 0, 64);
        $db = getDB();
        $st = $db->prepare(
            'SELECT id FROM ' . self::NOTICES_TABLE . '
             WHERE dedupe_key = ? AND created_at > (NOW() - INTERVAL ' . (int) self::DEDUPE_WINDOW . ' SECOND)
             LIMIT 1'
        );
        $st->execute([$dedupeKey]);
        if ($st->fetchColumn()) {
            return ['deduped' => true];
        }
        $ins = $db->prepare(
            'INSERT INTO ' . self::NOTICES_TABLE . ' (created_at, severity, title, body, source, dedupe_key)
             VALUES (NOW(), ?, ?, ?, ?, ?)'
        );
        $ins->execute([$severity, mb_substr($title, 0, 150), $body, mb_substr($source, 0, 32), $dedupeKey]);
        $id = (int) $db->lastInsertId();
        writeAuditLog('ai-engineer', 'notice', $id, $title, 'create', $_SESSION['user_id'] ?? null);

        $s = self::settings();
        if ($s['notice_email'] && in_array($severity, ['warn', 'critical'], true) && !self::quietHoursNow()) {
            if (self::emailNotice($severity, $title, $body)) {
                $db->prepare('UPDATE ' . self::NOTICES_TABLE . ' SET emailed_at = NOW() WHERE id = ?')->execute([$id]);
            }
        }
        return ['id' => $id];
    }

    /**
     * Read the latest health check results and turn warn/fail results into
     * notices. The core health cron already writes those rows; the plugin does
     * not run its own checks and never duplicates the core e-mails.
     *
     * @return int number of new notices created
     */
    public static function watch(): int
    {
        if (!self::enabled()) {
            return 0;
        }
        require_once dirname(__DIR__, 3) . '/web/src/services/HealthService.php';
        $made = 0;
        try {
            $checks = \HealthService::checks();
        } catch (\Throwable $e) {
            return 0;
        }
        foreach ($checks as $key => $check) {
            $status = strtolower((string) ($check['status'] ?? ''));
            if (!in_array($status, ['warn', 'fail'], true) || empty($check['checked_at'])) {
                continue;
            }
            $severity = $status === 'fail' ? 'critical' : 'warn';
            $message = trim((string) ($check['message'] ?? ''));
            $res = self::notify(
                $severity,
                ucfirst((string) $key) . ' - ' . strtoupper($status),
                $message !== '' ? $message : ucfirst((string) $key) . ' health check is ' . $status . '.',
                'health:' . (string) $key
            );
            if (isset($res['id'])) {
                $made++;
            }
        }
        return $made;
    }

    /** @return list<array<string, mixed>> newest notices for the pages */
    public static function recentNotices(int $limit = 12): array
    {
        $st = getDB()->prepare(
            'SELECT id, created_at, severity, title, body, read_at, emailed_at
             FROM ' . self::NOTICES_TABLE . ' ORDER BY id DESC LIMIT ' . max(1, min(50, $limit))
        );
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function unreadCount(): int
    {
        try {
            return (int) getDB()->query('SELECT COUNT(*) FROM ' . self::NOTICES_TABLE . ' WHERE read_at IS NULL')->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function markAllRead(): void
    {
        getDB()->exec('UPDATE ' . self::NOTICES_TABLE . ' SET read_at = NOW() WHERE read_at IS NULL');
    }

    /**
     * One concise mail to every active admin, through the portal's own
     * health-alarm template. A mail failure must never break the operation.
     */
    private static function emailNotice(string $severity, string $title, string $body): bool
    {
        try {
            require_once dirname(__DIR__, 3) . '/web/src/services/MailTemplateService.php';
            $admins = getDB()->query(
                "SELECT id, email FROM sys_users
                 WHERE role = 'admin' AND email IS NOT NULL AND email != '' AND is_active = 1"
            )->fetchAll(PDO::FETCH_ASSOC);
            $name = self::settings()['name'];
            $ok = false;
            foreach ($admins as $a) {
                $lang = \MailTemplateService::languageFor($a['email'], (int) $a['id']);
                $blocks = \MailTemplateService::inLanguage($lang, fn() => [
                    'problems' => \MailTemplateService::detailsBlock('', [
                        $name . ' - ' . ucfirst($severity) . ': ' . $title
                            => mb_substr($body, 0, 600),
                    ]),
                ]);
                $res = \MailTemplateService::send('health_alarm', $a['email'], $lang, [
                    'count' => '1',
                    'checks' => $name,
                    'host' => gethostname() ?: 'aipbx',
                    'date' => date('d.m.Y H:i:s'),
                    'portal_link' => '/',
                ], $blocks);
                $ok = $ok || !empty($res['success']);
            }
            return $ok;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
