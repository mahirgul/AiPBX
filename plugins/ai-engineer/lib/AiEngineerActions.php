<?php
declare(strict_types=1);

/**
 * Admin changes asked for in plain language.
 *
 * The language model may only NAME an action and its arguments. This class
 * validates them and then calls the same core services the portal's own pages
 * use (ExtensionService, IVRService, TimeConditionService), so a change made
 * by the engineer behaves exactly like one made by hand: the same checks, the
 * same pending-sync queue, and the same audit trail.
 *
 * Supported actions:
 *   - extension.create   add a SIP extension with a generated password
 *   - extension.delete   remove an extension from its user record
 *   - ivr.create         create an IVR menu with digit options to extensions
 *   - oncall.schedule    create a time group + time condition: working hours
 *                        go to the business destination, everything else goes
 *                        to the on-call destination
 *
 * Rules run first so simple commands work with no model. A model is asked for
 * freer phrasing. Anything outside this small table is a normal chat question.
 */

final class AiEngineerActions
{
    /** Time group day numbers: 1 = Monday ... 7 = Sunday. */
    public const DAYS = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7];

    private const ACTIONS = ['extension.create', 'extension.delete', 'ivr.create', 'oncall.schedule'];

    public static function isAdmin(): bool
    {
        if (function_exists('userHasRole')) {
            try {
                return (bool) userHasRole('admin');
            } catch (\Throwable $e) {
            }
        }
        return (string) ($_SESSION['user_role'] ?? '') === 'admin';
    }

    /**
     * Resolve one plain-language request into a validated action, or null when
     * the message is not one of the supported changes.
     *
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @return array{action: string, arguments: array<string, mixed>, source: string}|null
     */
    public static function plan(string $request, array $duty): ?array
    {
        $request = trim($request);
        if ($request === '') {
            return null;
        }
        $rules = self::fromRules($request);
        if ($rules !== null) {
            return $rules;
        }
        if (!self::looksLikeChange($request)) {
            return null;
        }
        return self::fromModel($request, $duty);
    }

    // ---------------------------------------------------------------- planner

    private static function fromRules(string $request): ?array
    {
        if (preg_match('/\?\s*$/', $request)) {
            return null;
        }
        if (preg_match('/^\s*(?:how|what|why|when|where|who|explain|show|tell|describe|is|are|does|do|should)\b/i', $request)) {
            return null;
        }
        if (preg_match('/\b(?:remove|delete|drop)\s+(?:the\s+|our\s+)?(?:extension|ext)\.?\s+(\d{3,6})\b/i', $request, $m)) {
            return self::build('extension.delete', ['extension' => $m[1]], 'rules');
        }
        if (preg_match('/\b(?:add|create|new|make)\s+(?:an?\s+|the\s+)?(?:extension|ext)\.?\s+(\d{3,6})\b(?:\s*(?:for|named|called|to|[-:])\s*([^.;\n]{1,80}))?/i', $request, $m)) {
            $name = isset($m[2]) ? trim((string) preg_replace('/\s+(?:with|and)\s+.*$/i', '', (string) $m[2])) : '';
            if ($name === '') {
                $name = 'Extension ' . $m[1];
            }
            return self::build('extension.create', ['extension' => $m[1], 'name' => $name], 'rules');
        }
        if (preg_match('/\b(?:create|add|new|make)\s+(?:an?\s+)?ivr\b/i', $request)) {
            if (preg_match_all('/\b(?:press|option|digit)\s*(\d)\b[^.;\n]{0,40}?(?:extension|ext)\.?\s*(\d{3,6})\b/i', $request, $mm, PREG_SET_ORDER)) {
                $options = [];
                foreach ($mm as $o) {
                    $options[] = ['digit' => $o[1], 'extension' => $o[2]];
                }
                $number = '';
                if (preg_match('/\b(?:on|at|number)\s*(?:number\s*)?(\d{3,6})\b/i', $request, $nm)) {
                    $number = $nm[1];
                }
                $title = 'Main Menu';
                if (preg_match('/\bivr\b[^.;\n]{0,40}?(?:named|called|titled|for)\s+["\']?([^"\',.;\n]{1,60}?)["\']?(?=\s+(?:on|at|with|press|number)\b|[,.]|$)/i', $request, $tm)) {
                    $title = trim($tm[1]);
                }
                return self::build('ivr.create', [
                    'title' => $title,
                    'number' => $number,
                    'options' => $options,
                ], 'rules');
            }
            return null;
        }
        return null;
    }

    private static function looksLikeChange(string $request): bool
    {
        if (preg_match('/\?\s*$/', $request)) {
            return false;
        }
        if (preg_match('/^\s*(?:how|what|why|when|where|who|explain|show|tell|describe)\b/i', $request)) {
            return false;
        }
        return (bool) preg_match('/\b(?:add|create|new|remove|delete|drop|set\s*up|setup|configure|schedule|on[-\s]?call|ivr|extension|ext\.?|assign|give|put|move|route|forward|make)\b/i', $request);
    }

    /**
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @return array{action: string, arguments: array<string, mixed>, source: string}|null
     */
    private static function fromModel(string $request, array $duty): ?array
    {
        try {
            $raw = AiEngineer::askSource((string) ($duty['source'] ?? 'system'), self::plannerPrompt($request));
        } catch (\Throwable $e) {
            return null;
        }
        return self::parseModelReply($raw);
    }

    private static function plannerPrompt(string $request): string
    {
        return <<<TXT
You turn one administrator request about an AiPBX phone system into ONE JSON change action. Pick exactly one action from this list:
- extension.create: arguments {"extension":"105","name":"Jane Doe"}
- extension.delete: arguments {"extension":"105"}
- ivr.create: arguments {"title":"Main Menu","number":"700","options":[{"digit":"1","extension":"101"}]}
- oncall.schedule: arguments {"title":"On-call schedule","days":["mon","tue","wed","thu","fri"],"open":"09:00","close":"17:00","business":"extension:101","oncall":"extension:105","number":""}

Rules:
- Extension numbers and IVR internal numbers are 3 to 6 digits.
- days use mon, tue, wed, thu, fri, sat, sun.
- open and close are 24-hour HH:MM. open starts working hours and close ends them.
- business is the destination during working hours; oncall is the destination outside working hours. Destinations are "extension:<digits>" or "hangup".
- number is an optional internal dial number for the time condition; use "" when the request did not ask for one.
- ivr.create needs at least one option: "digit" is one key (0-9) and "extension" is the 3-6 digit extension it reaches.
- If the request is a question, a greeting, or not one of these changes, answer {"action":"none"}.

Reply with JSON only. No prose. No code fence.
{"action":"<action name>","arguments":{...}}

Request:
{$request}
TXT;
    }

    /** @return array{action: string, arguments: array<string, mixed>, source: string}|null */
    public static function parseModelReply(string $raw): ?array
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $text, $m)) {
            $text = trim($m[1]);
        }
        $data = null;
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $data = json_decode($m[0], true);
        }
        if (!is_array($data)) {
            return null;
        }
        $action = trim((string) ($data['action'] ?? ''));
        if (!in_array($action, self::ACTIONS, true)) {
            return null;
        }
        $args = is_array($data['arguments'] ?? null) ? $data['arguments'] : [];
        return self::build($action, $args, 'model');
    }

    /**
     * Validate one action and its arguments. Wrong values are refused, never
     * guessed into a change.
     *
     * @param array<string, mixed> $args
     * @return array{action: string, arguments: array<string, mixed>, source: string}|null
     */
    public static function build(string $action, array $args, string $source): ?array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            return null;
        }
        if ($action === 'extension.create') {
            $ext = self::digits($args['extension'] ?? '', 3, 6);
            $name = self::cleanText($args['name'] ?? '', 80);
            if ($ext === null || $name === null) {
                return null;
            }
            return ['action' => $action, 'arguments' => ['extension' => $ext, 'name' => $name], 'source' => $source];
        }
        if ($action === 'extension.delete') {
            $ext = self::digits($args['extension'] ?? '', 3, 6);
            if ($ext === null) {
                return null;
            }
            return ['action' => $action, 'arguments' => ['extension' => $ext], 'source' => $source];
        }
        if ($action === 'ivr.create') {
            $title = self::cleanText($args['title'] ?? '', 80);
            $number = trim((string) ($args['number'] ?? ''));
            if ($number !== '' && self::digits($number, 3, 6) === null) {
                return null;
            }
            $rawOptions = $args['options'] ?? [];
            if (!is_array($rawOptions)) {
                return null;
            }
            // Accept {"1":"101"} as well as [{"digit":"1","extension":"101"}].
            if ($rawOptions !== [] && !is_array(reset($rawOptions))) {
                $map = [];
                foreach ($rawOptions as $digit => $target) {
                    $map[] = ['digit' => (string) $digit, 'extension' => (string) $target];
                }
                $rawOptions = $map;
            }
            $options = [];
            $seen = [];
            foreach ($rawOptions as $opt) {
                if (!is_array($opt)) {
                    return null;
                }
                $digit = trim((string) ($opt['digit'] ?? ''));
                $ext = self::digits($opt['extension'] ?? '', 3, 6);
                if (!preg_match('/^[0-9]$/', $digit) || $ext === null || isset($seen[$digit])) {
                    return null;
                }
                $seen[$digit] = true;
                $options[] = ['digit' => $digit, 'extension' => $ext];
            }
            if ($title === null || count($options) < 1 || count($options) > 10) {
                return null;
            }
            usort($options, static fn(array $a, array $b): int => strcmp($a['digit'], $b['digit']));
            return ['action' => $action, 'arguments' => [
                'title' => $title,
                'number' => $number !== '' ? $number : '',
                'options' => $options,
            ], 'source' => $source];
        }

        // oncall.schedule
        $title = self::cleanText($args['title'] ?? 'On-call schedule', 80);
        $days = self::parseDays($args['days'] ?? null);
        $open = self::clock($args['open'] ?? null);
        $close = self::clock($args['close'] ?? null);
        $business = self::destination($args['business'] ?? 'hangup');
        $oncall = self::destination($args['oncall'] ?? null);
        $number = trim((string) ($args['number'] ?? ''));
        if ($title === null || $days === null || $open === null || $close === null
            || $open === $close || $business === null || $oncall === null
            || ($number !== '' && self::digits($number, 3, 6) === null)) {
            return null;
        }
        return ['action' => $action, 'arguments' => [
            'title' => $title,
            'days' => $days,
            'open' => $open,
            'close' => $close,
            'business' => $business,
            'oncall' => $oncall,
            'number' => $number !== '' ? $number : '',
        ], 'source' => $source];
    }

    // ---------------------------------------------------------------- execute

    /**
     * Apply one validated action through the core services.
     *
     * @param array{action: string, arguments: array<string, mixed>, source: string} $plan
     * @return array{success: bool, message?: string, error?: string, action?: string}
     */
    public static function execute(array $plan): array
    {
        $action = (string) ($plan['action'] ?? '');
        $args = is_array($plan['arguments'] ?? null) ? $plan['arguments'] : [];
        $csrf = (string) ($_SESSION['csrf_token'] ?? '');
        if ($csrf === '' || !verifyCSRFToken($csrf)) {
            return ['success' => false, 'error' => 'The session security token is missing. Reload the page and try again.', 'action' => $action];
        }
        try {
            $message = match ($action) {
                'extension.create' => self::createExtension($args, $csrf),
                'extension.delete' => self::deleteExtension($args, $csrf),
                'ivr.create' => self::createIvr($args, $csrf),
                'oncall.schedule' => self::createOncall($args, $csrf),
                default => throw new \RuntimeException('Unknown action.'),
            };
            writeAuditLog('ai-engineer', 'action', 0,
                mb_substr('Engineer action: ' . $action . ' - ' . $message, 0, 255),
                'update', $_SESSION['user_id'] ?? null);
            return ['success' => true, 'message' => $message, 'action' => $action];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'action' => $action];
        }
    }

    /** @param array<string, mixed> $a */
    private static function createExtension(array $a, string $csrf): string
    {
        require_once dirname(__DIR__, 3) . '/web/src/services/ExtensionService.php';
        $ext = (string) $a['extension'];
        $name = (string) $a['name'];
        $password = self::randomPassword();
        $res = \ExtensionService::saveExtension([
            'csrf_token' => $csrf,
            'user_id' => 0,
            'extension' => $ext,
            'full_name' => $name,
            'sip_password' => $password,
            'extension_type' => 'sip',
            'sip_auth_digest' => 1,
            'is_active' => 1,
        ]);
        $msg = self::coreMessage($res, 'Extension saved.');
        return $msg . ' Name: ' . $name . '. SIP password: ' . $password . '. Changes wait for Apply.';
    }

    /** @param array<string, mixed> $a */
    private static function deleteExtension(array $a, string $csrf): string
    {
        require_once dirname(__DIR__, 3) . '/web/src/services/ExtensionService.php';
        $ext = (string) $a['extension'];
        $st = getDB()->prepare('SELECT id, full_name FROM sys_users WHERE extension = ? LIMIT 1');
        $st->execute([$ext]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \RuntimeException('There is no extension ' . $ext . '.');
        }
        $res = \ExtensionService::removeExtension((int) $row['id'], $csrf);
        $msg = self::coreMessage($res, 'Extension removed.');
        return $msg . ' Changes wait for Apply.';
    }

    /** @param array<string, mixed> $a */
    private static function createIvr(array $a, string $csrf): string
    {
        require_once dirname(__DIR__, 3) . '/web/src/services/IVRService.php';
        $title = (string) $a['title'];
        $number = (string) ($a['number'] ?? '');
        $res = \IVRService::saveIVR([
            'csrf_token' => $csrf,
            'ivr_id' => 0,
            'title' => $title,
            'prompt_file' => 'custom/welcome',
            'internal_number' => $number,
            'timeout_seconds' => 10,
            'max_failures' => 3,
            'timeout_repeat' => 0,
            'allow_direct_dial' => 0,
            'digit_timeout' => 3,
            'timeout_dest_type' => 'hangup',
            'timeout_dest_id' => '',
            'invalid_dest_type' => 'hangup',
            'invalid_dest_id' => '',
            'is_active' => 1,
            'language' => '',
        ]);
        self::coreMessage($res, 'IVR saved.');

        $st = getDB()->prepare('SELECT id FROM pbx_ivrs WHERE title = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$title]);
        $id = (int) $st->fetchColumn();
        if ($id <= 0) {
            throw new \RuntimeException('The IVR was saved, but its record could not be found.');
        }
        $parts = [];
        foreach ((array) ($a['options'] ?? []) as $opt) {
            $digit = (string) ($opt['digit'] ?? '');
            $ext = (string) ($opt['extension'] ?? '');
            $entry = \IVRService::saveIVREntry([
                'csrf_token' => $csrf,
                'ivr_id' => $id,
                'digit' => $digit,
                'dest_type' => 'extension',
                'dest_id' => $ext,
            ]);
            if (empty($entry['success'])) {
                throw new \RuntimeException('IVR saved, but option ' . $digit . ' failed: ' . (string) ($entry['error'] ?? 'unknown error'));
            }
            $parts[] = 'press ' . $digit . ' -> extension ' . $ext;
        }
        $on = $number !== '' ? ' on number ' . $number : '';
        return 'Created IVR "' . $title . '"' . $on . ': ' . implode(', ', $parts) . '. Changes wait for Apply.';
    }

    /** @param array<string, mixed> $a */
    private static function createOncall(array $a, string $csrf): string
    {
        require_once dirname(__DIR__, 3) . '/web/src/services/TimeConditionService.php';
        $title = (string) $a['title'];
        $days = array_map(static fn(string $d): int => self::DAYS[$d], (array) $a['days']);
        $open = (string) $a['open'];
        $close = (string) $a['close'];
        $business = (array) $a['business'];
        $oncall = (array) $a['oncall'];
        $number = (string) ($a['number'] ?? '');
        $groupTitle = $title . ' hours';

        $g = \TimeConditionService::saveTimeGroup([
            'csrf_token' => $csrf,
            'tg_id' => 0,
            'title' => $groupTitle,
            'time_start' => $open,
            'time_end' => $close,
            'days' => $days,
            'is_active' => 1,
            'holidays' => '',
            'holiday_calendars' => [],
        ]);
        self::coreMessage($g, 'Time group saved.');
        $st = getDB()->prepare('SELECT id FROM pbx_time_groups WHERE title = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$groupTitle]);
        $tgId = (int) $st->fetchColumn();
        if ($tgId <= 0) {
            throw new \RuntimeException('The time group was saved, but its record could not be found.');
        }

        $tc = \TimeConditionService::saveTimeCondition([
            'csrf_token' => $csrf,
            'tc_id' => 0,
            'title' => $title,
            'time_group_id' => $tgId,
            'match_dest_type' => (string) $business[0],
            'match_dest_id' => (string) $business[1],
            'nomatch_dest_type' => (string) $oncall[0],
            'nomatch_dest_id' => (string) $oncall[1],
            'rules' => [],
            'internal_number' => $number,
            'is_active' => 1,
        ]);
        self::coreMessage($tc, 'Time condition saved.');
        $st = getDB()->prepare('SELECT id FROM pbx_time_conditions WHERE title = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$title]);
        $tcId = (int) $st->fetchColumn();

        return sprintf(
            'Created on-call schedule "%s" (time condition #%d): %s %s-%s goes to %s; outside those hours goes to %s.%s Changes wait for Apply.',
            $title,
            $tcId,
            implode(', ', (array) $a['days']),
            $open,
            $close,
            self::destLabel($business),
            self::destLabel($oncall),
            $number !== '' ? ' Dial ' . $number . ' to reach it.' : ''
        );
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string, mixed> $res */
    private static function coreMessage(array $res, string $fallback): string
    {
        if (empty($res['success'])) {
            throw new \RuntimeException((string) ($res['error'] ?? $fallback));
        }
        return (string) ($res['message'] ?? $fallback);
    }

    private static function randomPassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }

    private static function digits(mixed $value, int $min, int $max): ?string
    {
        $text = trim((string) $value);
        if (!preg_match('/^\d{' . $min . ',' . $max . '}$/', $text)) {
            return null;
        }
        return $text;
    }

    private static function cleanText(mixed $value, int $max): ?string
    {
        $text = trim((string) $value);
        if ($text === '' || mb_strlen($text) > $max || !preg_match('/^[\p{L}\p{N} .\'_&()-]+$/u', $text)) {
            return null;
        }
        return $text;
    }

    private static function clock(mixed $value): ?string
    {
        $text = strtolower(trim((string) $value));
        if ($text === '') {
            return null;
        }
        if (!preg_match('/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)?$/', $text, $m)) {
            return null;
        }
        $hour = (int) $m[1];
        $minute = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
        $meridiem = $m[3] ?? '';
        if ($meridiem !== '') {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            if ($meridiem === 'am' && $hour === 12) {
                $hour = 0;
            } elseif ($meridiem === 'pm' && $hour !== 12) {
                $hour += 12;
            }
        }
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            return null;
        }
        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * @return list<string>|null ordered day keys
     */
    private static function parseDays(mixed $raw): ?array
    {
        $items = [];
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw)) {
            $text = strtolower(trim($raw));
            if ($text === '') {
                return null;
            }
            $text = str_replace(['every day', 'everyday', 'all days', 'daily'], 'mon tue wed thu fri sat sun', $text);
            $text = str_replace(['weekdays', 'business days', 'working days'], 'mon tue wed thu fri', $text);
            $text = str_replace(['weekends', 'weekend'], 'sat sun', $text);
            $text = str_replace([' to ', ' through ', ' thru ', ' until '], '-', $text);
            $items = preg_split('/[\s,;]+|\band\b/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        } else {
            return null;
        }
        $full = ['monday' => 'mon', 'tuesday' => 'tue', 'wednesday' => 'wed', 'thursday' => 'thu', 'friday' => 'fri', 'saturday' => 'sat', 'sunday' => 'sun'];
        $set = [];
        foreach ($items as $item) {
            $parts = preg_split('/\s*-\s*/', strtolower(trim((string) $item))) ?: [];
            if (count($parts) === 2) {
                $a = $full[$parts[0]] ?? $parts[0];
                $b = $full[$parts[1]] ?? $parts[1];
                if (!isset(self::DAYS[$a]) || !isset(self::DAYS[$b]) || self::DAYS[$a] > self::DAYS[$b]) {
                    return null;
                }
                for ($d = self::DAYS[$a]; $d <= self::DAYS[$b]; $d++) {
                    $set[$d] = true;
                }
                continue;
            }
            $day = $full[$parts[0] ?? ''] ?? ($parts[0] ?? '');
            if (!isset(self::DAYS[$day])) {
                return null;
            }
            $set[self::DAYS[$day]] = true;
        }
        if ($set === []) {
            return null;
        }
        ksort($set);
        $out = [];
        foreach (array_keys($set) as $n) {
            $out[] = (string) array_search($n, self::DAYS, true);
        }
        return $out;
    }

    /**
     * @return array{0: string, 1: string}|null [dest_type, dest_id]
     */
    private static function destination(mixed $raw): ?array
    {
        if (is_array($raw)) {
            $type = strtolower(trim((string) ($raw['type'] ?? '')));
            $id = trim((string) ($raw['id'] ?? ''));
            return self::normalizeDestination($type, $id);
        }
        $text = strtolower(trim((string) $raw));
        if ($text === '') {
            return null;
        }
        if (preg_match('/\b(?:hangup|hang\s*up|disconnect|end\s+the\s+call|end\s+call)\b/', $text)) {
            return ['hangup', ''];
        }
        if (preg_match('/\bextension\b|\bext\.?\b/', $text) && preg_match('/(\d{3,6})/', $text, $m)) {
            return ['extension', $m[1]];
        }
        if (preg_match('/^\d{3,6}$/', $text)) {
            return ['extension', $text];
        }
        return null;
    }

    /** @return array{0: string, 1: string}|null */
    private static function normalizeDestination(string $type, string $id): ?array
    {
        $type = strtolower(trim($type));
        $id = trim($id);
        if ($type === 'hangup' || $type === '') {
            return $type === 'hangup' ? ['hangup', ''] : null;
        }
        if ($type === 'extension' || $type === 'ext') {
            $ext = self::digits($id, 3, 6);
            return $ext !== null ? ['extension', $ext] : null;
        }
        if ($type === 'voicemail') {
            $ext = self::digits($id, 3, 6);
            return $ext !== null ? ['voicemail', $ext] : null;
        }
        return null;
    }

    /** @param array{0: string, 1: string} $dest */
    private static function destLabel(array $dest): string
    {
        if ($dest[0] === 'hangup') {
            return 'hangup';
        }
        return $dest[0] . ' ' . $dest[1];
    }
}
