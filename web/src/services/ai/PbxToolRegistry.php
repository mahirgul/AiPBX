<?php

declare(strict_types=1);

require_once __DIR__ . '/../LocalAiService.php';
require_once __DIR__ . '/../PhonebookService.php';
require_once __DIR__ . '/../MailTemplateService.php';
require_once __DIR__ . '/../VoicemailService.php';
require_once __DIR__ . '/../PrivacyService.php';
require_once __DIR__ . '/../../core/PortalHooks.php';
require_once __DIR__ . '/../../queue_helper.php';
require_once __DIR__ . '/../../repositories/MyPhoneRepository.php';
require_once __DIR__ . '/ReminderService.php';
require_once __DIR__ . '/AppointmentService.php';

/**
 * Single source of truth for PBX tools exposed to AI assistants (local LLMs,
 * cloud tool-calling, OpenAI Realtime, and external MCP/HTTP agents).
 */
final class PbxToolRegistry
{
    /** @var (callable(): array<string, string>)|null */
    public static $pjsipStatusesProvider = null;
    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [
            [
                'name' => 'find_person',
                'description' => 'Find an internal extension or phonebook contact by name, role, or number.',
                'kind' => 'lookup',
                'confirm' => false,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Person name, role, or phone/extension number'],
                    ],
                    'required' => ['query'],
                ],
                'input_examples' => [
                    ['query' => 'Jane Doe'],
                    ['query' => 'Accounting'],
                ],
            ],
            [
                'name' => 'extension_state',
                'description' => 'Check whether an extension is available, on DND, forwarded, or offline.',
                'kind' => 'lookup',
                'confirm' => false,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Internal extension number'],
                    ],
                    'required' => ['extension'],
                ],
                'input_examples' => [
                    ['extension' => '101'],
                ],
            ],
            [
                'name' => 'transfer_call',
                'description' => 'Transfer the caller to an extension or target, optionally with a spoken announcement.',
                'kind' => 'action',
                'confirm' => false,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'description' => 'Target extension or destination id'],
                        'announce' => ['type' => 'string', 'description' => 'Optional announcement text for warm transfer'],
                    ],
                    'required' => ['target'],
                ],
                'input_examples' => [
                    ['target' => '101'],
                    ['target' => '101', 'announce' => 'Alex calling about invoice 402'],
                ],
            ],
            [
                'name' => 'leave_message',
                'description' => 'Leave a written note or message for a person when they cannot take the call (requires caller confirmation).',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'recipient' => ['type' => 'string', 'description' => 'Recipient extension or full name'],
                        'message' => ['type' => 'string', 'description' => 'Message text from the caller'],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after the caller verbally confirmed'],
                    ],
                    'required' => ['recipient', 'message', 'confirmed'],
                ],
                'input_examples' => [
                    ['recipient' => '101', 'message' => 'Please call back regarding the order status.', 'confirmed' => true],
                ],
            ],
            [
                'name' => 'reminder_create',
                'description' => 'Schedule a reminder call at a specific date/time for an extension (requires caller confirmation).',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'self',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Target extension number'],
                        'remind_at' => ['type' => 'string', 'description' => 'ISO date/time e.g. 2026-11-22 09:00'],
                        'message' => ['type' => 'string', 'description' => 'Reminder message'],
                        'recurrence' => ['type' => 'string', 'enum' => ['none', 'daily', 'weekdays']],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after caller confirmation'],
                    ],
                    'required' => ['extension', 'remind_at', 'message', 'confirmed'],
                ],
                'input_examples' => [
                    ['extension' => '101', 'remind_at' => '2026-11-22 09:00', 'message' => 'Join client call', 'recurrence' => 'none', 'confirmed' => true],
                    ['extension' => '101', 'remind_at' => '2026-11-23 08:30', 'message' => 'Daily standup', 'recurrence' => 'weekdays', 'confirmed' => true],
                ],
            ],
            [
                'name' => 'wakeup_call',
                'description' => 'Schedule a wake-up call for an extension (requires caller confirmation).',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'self',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Target extension number'],
                        'remind_at' => ['type' => 'string', 'description' => 'ISO date/time e.g. 2026-11-22 07:30'],
                        'recurrence' => ['type' => 'string', 'enum' => ['none', 'daily', 'weekdays']],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after caller confirmation'],
                    ],
                    'required' => ['extension', 'remind_at', 'confirmed'],
                ],
                'input_examples' => [
                    ['extension' => '204', 'remind_at' => '2026-11-22 07:30', 'recurrence' => 'none', 'confirmed' => true],
                ],
            ],
            [
                'name' => 'reminder_list',
                'description' => 'List upcoming pending reminders and wake-up calls for an extension.',
                'kind' => 'lookup',
                'confirm' => false,
                'permission' => 'self',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Extension number'],
                    ],
                    'required' => ['extension'],
                ],
                'input_examples' => [
                    ['extension' => '101'],
                ],
            ],
            [
                'name' => 'reminder_cancel',
                'description' => 'Cancel a pending reminder or wake-up call by its ID (requires caller confirmation).',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'self',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Reminder ID'],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after caller confirmation'],
                    ],
                    'required' => ['id', 'confirmed'],
                ],
                'input_examples' => [
                    ['id' => 14, 'confirmed' => true],
                ],
            ],
            [
                'name' => 'set_dnd',
                'description' => 'Enable or disable Do Not Disturb (DND) on an extension (requires caller confirmation).',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'self',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Extension number'],
                        'enabled' => ['type' => 'boolean', 'description' => 'True to enable DND, false to disable'],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after caller confirmation'],
                    ],
                    'required' => ['extension', 'enabled', 'confirmed'],
                ],
                'input_examples' => [
                    ['extension' => '101', 'enabled' => true, 'confirmed' => true],
                    ['extension' => '101', 'enabled' => false, 'confirmed' => true],
                ],
            ],
            [
                'name' => 'set_forward',
                'description' => 'Set or clear unconditional call forwarding on an extension (requires caller confirmation).',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'self',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Extension number'],
                        'target' => ['type' => 'string', 'description' => 'Forward destination number, or empty string to cancel'],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after caller confirmation'],
                    ],
                    'required' => ['extension', 'target', 'confirmed'],
                ],
                'input_examples' => [
                    ['extension' => '101', 'target' => '105', 'confirmed' => true],
                    ['extension' => '101', 'target' => '', 'confirmed' => true],
                ],
            ],
            [
                'name' => 'queue_pause',
                'description' => 'Pause or unpause an agent in queues (requires caller confirmation).',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'self',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Agent extension number'],
                        'paused' => ['type' => 'boolean', 'description' => 'True to pause, false to unpause'],
                        'reason' => ['type' => 'string', 'description' => 'Optional break reason'],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after caller confirmation'],
                    ],
                    'required' => ['extension', 'paused', 'confirmed'],
                ],
                'input_examples' => [
                    ['extension' => '101', 'paused' => true, 'reason' => 'Lunch', 'confirmed' => true],
                    ['extension' => '101', 'paused' => false, 'confirmed' => true],
                ],
            ],
            [
                'name' => 'my_missed_calls',
                'description' => 'List recent missed calls for an extension.',
                'kind' => 'lookup',
                'confirm' => false,
                'permission' => 'self',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Extension number'],
                    ],
                    'required' => ['extension'],
                ],
                'input_examples' => [
                    ['extension' => '101'],
                ],
            ],
            [
                'name' => 'my_voicemails',
                'description' => 'List voicemail messages and transcripts for an extension.',
                'kind' => 'lookup',
                'confirm' => false,
                'permission' => 'self',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Extension number'],
                    ],
                    'required' => ['extension'],
                ],
                'input_examples' => [
                    ['extension' => '101'],
                ],
            ],
            [
                'name' => 'send_dtmf',
                'description' => 'Send DTMF keypad digits (0-9, *, #, or w for a 0.5s pause) on the active call channel (for example to dial a sub-extension or choose an IVR menu option).',
                'kind' => 'action',
                'confirm' => false,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'digits' => ['type' => 'string', 'description' => 'DTMF digits to press (0-9, *, #, w)'],
                        'pause_ms' => ['type' => 'integer', 'description' => 'Pause between tones in milliseconds (default 100)'],
                    ],
                    'required' => ['digits'],
                ],
                'input_examples' => [
                    ['digits' => '1000#'],
                    ['digits' => '1w205', 'pause_ms' => 150],
                ],
            ],
            [
                'name' => 'collect_dtmf',
                'description' => 'Wait for and read DTMF keypad digits pressed by the caller on their phone (for example TC ID, subscriber number, or menu choice).',
                'kind' => 'lookup',
                'confirm' => false,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'max_digits' => ['type' => 'integer', 'description' => 'Maximum digits to collect (1-32, default 11)'],
                        'timeout_sec' => ['type' => 'integer', 'description' => 'Seconds to wait for input (2-20, default 8)'],
                        'terminator' => ['type' => 'string', 'description' => 'Optional terminating key such as #'],
                    ],
                    'required' => [],
                ],
                'input_examples' => [
                    ['max_digits' => 11, 'timeout_sec' => 10, 'terminator' => '#'],
                ],
            ],
            [
                'name' => 'dial_and_navigate',
                'description' => 'Dial an external or internal phone number, wait for answer, listen to any IVR/greeting, automatically press a sub-extension or menu digits via DTMF, and connect/transfer to the requester (requires caller confirmation).',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'target_number' => ['type' => 'string', 'description' => 'Phone number to dial'],
                        'requester_ext' => ['type' => 'string', 'description' => 'Requester extension to bridge or call back (defaults to caller extension)'],
                        'target_dtmf' => ['type' => 'string', 'description' => 'Known sub-extension or DTMF sequence (e.g. 1000) to dial once answered'],
                        'goal' => ['type' => 'string', 'description' => 'Target department or person goal for IVR navigation (e.g. müşteri temsilcisi)'],
                        'mode' => ['type' => 'string', 'enum' => ['wait', 'callback'], 'description' => 'wait bridges immediately if requester stays on line; callback rings requester when representative answers'],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after the caller verbally confirmed'],
                    ],
                    'required' => ['target_number', 'confirmed'],
                ],
                'input_examples' => [
                    ['target_number' => '5550100', 'target_dtmf' => '1000', 'mode' => 'wait', 'confirmed' => true],
                    ['target_number' => '5550199', 'goal' => 'customer support', 'mode' => 'callback', 'confirmed' => true],
                ],
            ],
            [
                'name' => 'appointment_check_availability',
                'description' => 'Check available appointment time slots for a date (YYYY-MM-DD) without calendar clashes.',
                'kind' => 'lookup',
                'confirm' => false,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'date' => ['type' => 'string', 'description' => 'Date in YYYY-MM-DD format'],
                        'duration_minutes' => ['type' => 'integer', 'description' => 'Slot duration in minutes (default 30)'],
                        'extension' => ['type' => 'string', 'description' => 'Optional assigned staff extension'],
                    ],
                    'required' => ['date'],
                ],
                'input_examples' => [
                    ['date' => '2026-11-23', 'duration_minutes' => 30],
                    ['date' => '2026-11-23', 'duration_minutes' => 45, 'extension' => '102'],
                ],
            ],
            [
                'name' => 'appointment_book',
                'description' => 'Book an appointment after checking for calendar clashes (requires caller confirmation).',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Appointment reason or title'],
                        'customer_name' => ['type' => 'string', 'description' => 'Caller full name'],
                        'customer_phone' => ['type' => 'string', 'description' => 'Caller phone number'],
                        'starts_at' => ['type' => 'string', 'description' => 'Start date and time in YYYY-MM-DD HH:MM format'],
                        'duration_minutes' => ['type' => 'integer', 'description' => 'Duration in minutes (default 30)'],
                        'assigned_extension' => ['type' => 'string', 'description' => 'Optional assigned staff extension'],
                        'notes' => ['type' => 'string', 'description' => 'Optional notes'],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after the caller verbally confirmed'],
                    ],
                    'required' => ['starts_at', 'confirmed'],
                ],
                'input_examples' => [
                    ['title' => 'Consultation', 'customer_name' => 'Jane Doe', 'customer_phone' => '5550142', 'starts_at' => '2026-11-23 14:30', 'duration_minutes' => 30, 'confirmed' => true],
                    ['starts_at' => '2026-11-23 16:00', 'assigned_extension' => '102', 'confirmed' => true],
                ],
            ],
            [
                'name' => 'appointment_list',
                'description' => 'List upcoming scheduled or confirmed appointments.',
                'kind' => 'lookup',
                'confirm' => false,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'extension' => ['type' => 'string', 'description' => 'Optional staff extension filter'],
                        'customer_phone' => ['type' => 'string', 'description' => 'Optional caller phone filter'],
                    ],
                    'required' => [],
                ],
                'input_examples' => [
                    ['extension' => '102'],
                    ['customer_phone' => '5550142'],
                ],
            ],
            [
                'name' => 'appointment_cancel',
                'description' => 'Cancel an existing appointment by ID.',
                'kind' => 'action',
                'confirm' => true,
                'permission' => 'everyone',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Appointment ID to cancel'],
                        'confirmed' => ['type' => 'boolean', 'description' => 'True only after caller confirmation'],
                    ],
                    'required' => ['id', 'confirmed'],
                ],
                'input_examples' => [
                    ['id' => 42, 'confirmed' => true],
                ],
            ],
        ];
    }

    /**
     * @param list<string> $enabledNames
     * @return list<array<string, mixed>>
     */
    public static function forEnabled(array $enabledNames): array
    {
        if ($enabledNames === []) {
            return [];
        }
        $set = array_flip($enabledNames);
        return array_values(array_filter(self::all(), static fn (array $t): bool => isset($set[$t['name']])));
    }

    public static function findDefinition(string $name): ?array
    {
        foreach (self::all() as $t) {
            if ($t['name'] === $name) {
                return $t;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $context
     * @return array{ok: bool, kind: string, text: string, action?: array<string, mixed>}
     */
    public static function execute(string $name, array $args, array $context = []): array
    {
        $def = self::findDefinition($name);
        if ($def === null) {
            return ['ok' => false, 'kind' => 'lookup', 'text' => 'Unknown tool'];
        }
        $authExt = (string) preg_replace('/[^0-9]/', '', (string) ($context['auth_ext'] ?? ''));
        if (($def['permission'] ?? '') === 'self') {
            if ($authExt === '') {
                return ['ok' => false, 'kind' => (string) $def['kind'], 'text' => 'Permission denied: caller extension is required.'];
            }
            $argExt = isset($args['extension']) ? (string) preg_replace('/[^0-9]/', '', (string) $args['extension']) : '';
            if ($argExt !== '' && $argExt !== $authExt) {
                return ['ok' => false, 'kind' => (string) $def['kind'], 'text' => 'Permission denied: you can only manage your own extension.'];
            }
        } elseif ($name === 'dial_and_navigate') {
            if ($authExt === '') {
                return ['ok' => false, 'kind' => (string) $def['kind'], 'text' => 'Permission denied: caller extension is required.'];
            }
            $reqExt = isset($args['requester_ext']) ? (string) preg_replace('/[^0-9]/', '', (string) $args['requester_ext']) : '';
            if ($reqExt !== '' && $reqExt !== $authExt) {
                return ['ok' => false, 'kind' => (string) $def['kind'], 'text' => 'Permission denied: you can only manage your own extension.'];
            }
        }
        if (!empty($def['confirm']) && filter_var($args['confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN) !== true) {
            return ['ok' => false, 'kind' => (string) $def['kind'], 'text' => 'Caller confirmation required before running this tool.'];
        }

        return match ($name) {
            'find_person' => self::execFindPerson(trim((string) ($args['query'] ?? ''))),
            'extension_state' => self::execExtensionState(trim((string) ($args['extension'] ?? ''))),
            'transfer_call' => self::execTransferCall(
                trim((string) ($args['target'] ?? '')),
                trim((string) ($args['announce'] ?? ''))
            ),
            'leave_message' => self::execLeaveMessage(
                trim((string) ($args['recipient'] ?? '')),
                trim((string) ($args['message'] ?? '')),
                $context
            ),
            'reminder_create' => self::execReminderCreate(['extension' => $authExt] + $args, 'reminder'),
            'wakeup_call' => self::execReminderCreate(['extension' => $authExt] + $args, 'wakeup'),
            'reminder_list' => self::execReminderList($authExt),
            'reminder_cancel' => self::execReminderCancel((int) ($args['id'] ?? 0), $authExt),
            'set_dnd' => self::execSetDnd($authExt, !empty($args['enabled'])),
            'set_forward' => self::execSetForward($authExt, trim((string) ($args['target'] ?? ''))),
            'queue_pause' => self::execQueuePause($authExt, !empty($args['paused']), trim((string) ($args['reason'] ?? 'Break'))),
            'my_missed_calls' => self::execMyMissedCalls($authExt),
            'my_voicemails' => self::execMyVoicemails($authExt),
            'send_dtmf' => self::execSendDtmf($args, $context),
            'collect_dtmf' => self::execCollectDtmf($args),
            'dial_and_navigate' => self::execDialAndNavigate(['requester_ext' => $authExt] + $args, $context),
            'appointment_check_availability' => self::execAppointmentAvailability($args),
            'appointment_book' => self::execAppointmentBook($args, $context, $authExt),
            'appointment_list' => self::execAppointmentList($args, $context, $authExt),
            'appointment_cancel' => self::execAppointmentCancel($args, $context, $authExt),
            default => ['ok' => false, 'kind' => 'lookup', 'text' => 'Unsupported tool'],
        };
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execAppointmentAvailability(array $args): array
    {
        try {
            $res = AppointmentService::checkAvailability(
                (string) ($args['date'] ?? ''),
                (int) ($args['duration_minutes'] ?? 30),
                (string) ($args['extension'] ?? '')
            );
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'kind' => 'lookup', 'text' => $e->getMessage()];
        }
        $slots = $res['available_slots'];
        if ($slots === []) {
            return ['ok' => true, 'kind' => 'lookup', 'text' => "No available slots on {$res['date']}."];
        }
        return [
            'ok' => true,
            'kind' => 'lookup',
            'text' => sprintf('Available %d-min slots on %s: %s', $res['duration_minutes'], $res['date'], implode(', ', array_slice($slots, 0, 12))),
        ];
    }

    /** @param array<string, mixed> $context */
    private static function resolveCallerPhone(array $context): string
    {
        $caller = trim((string) ($context['caller'] ?? ''));
        if ($caller !== '') {
            return $caller;
        }
        return trim((string) ($context['caller_id'] ?? ''));
    }

    /**
     * Rejects anonymous/unknown/withheld/all-zero/too-short CallerIDs so unauthenticated callers
     * cannot list, book under, or cancel other anonymous callers' appointments.
     */
    private static function verifiedCallablePhone(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        $low = strtolower($trimmed);
        if (in_array($low, ['anonymous', 'unknown', 'restricted', 'private', 'unavailable', 'withheld', 'asterisk', 's'], true)) {
            return '';
        }
        $digits = preg_replace('/[^0-9]/', '', $trimmed) ?? '';
        if (strlen($digits) < 6 || strlen($digits) > 20 || trim($digits, '0') === '') {
            return '';
        }
        return str_starts_with($trimmed, '+') ? ('+' . $digits) : $digits;
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execAppointmentBook(array $args, array $context, string $authExt = ''): array
    {
        if (empty($args['confirmed'])) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Caller confirmation is required before booking an appointment.'];
        }
        $rawCallerPhone = self::resolveCallerPhone($context);
        $duration = (int) ($args['duration_minutes'] ?? 30);
        if ($authExt === '') {
            $phone = self::verifiedCallablePhone($rawCallerPhone);
            if ($phone === '') {
                return ['ok' => false, 'kind' => 'action', 'text' => 'Permission denied: a valid caller phone number is required to book an appointment.'];
            }
            $duration = max(5, min(60, $duration));
            if (count(AppointmentService::listUpcoming('', $phone, 4)) >= 3) {
                return ['ok' => false, 'kind' => 'action', 'text' => 'Maximum active upcoming appointments reached for this phone number.'];
            }
        } else {
            $phone = trim((string) ($args['customer_phone'] ?? ''));
            if ($phone === '') {
                $phone = $rawCallerPhone;
            }
        }
        $assignedExt = $authExt !== '' ? $authExt : trim((string) ($args['assigned_extension'] ?? ''));
        if ($assignedExt !== '' && !preg_match('/^[0-9]{2,10}$/D', $assignedExt)) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Invalid assigned extension.'];
        }
        $res = AppointmentService::book([
            'title' => (string) ($args['title'] ?? ''),
            'customer_name' => (string) ($args['customer_name'] ?? ''),
            'customer_phone' => $phone,
            'starts_at' => (string) ($args['starts_at'] ?? ''),
            'duration_minutes' => $duration,
            'assigned_extension' => $assignedExt,
            'notes' => (string) ($args['notes'] ?? ''),
            'source' => 'ai_voice',
        ]);
        if (empty($res['ok'])) {
            return ['ok' => false, 'kind' => 'action', 'text' => (string) ($res['error'] ?? 'Could not book appointment.')];
        }
        $a = $res['appointment'];
        return [
            'ok' => true,
            'kind' => 'action',
            'text' => sprintf('Appointment #%d booked for %s (%s - %s).', $a['id'], $a['title'], $a['starts_at'], $a['ends_at']),
        ];
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execAppointmentList(array $args, array $context, string $authExt = ''): array
    {
        $rawCallerPhone = self::resolveCallerPhone($context);
        if ($authExt === '') {
            $callerPhone = self::verifiedCallablePhone($rawCallerPhone);
            if ($callerPhone === '') {
                return ['ok' => false, 'kind' => 'lookup', 'text' => 'Permission denied: verified caller identity is required to list appointments.'];
            }
            $rows = AppointmentService::listUpcoming('', $callerPhone);
        } else {
            $reqExt = preg_replace('/[^0-9]/', '', (string) ($args['extension'] ?? '')) ?? '';
            if ($reqExt !== '' && $reqExt !== $authExt) {
                return ['ok' => false, 'kind' => 'lookup', 'text' => 'Permission denied: you can only list appointments for your own extension.'];
            }
            $rows = AppointmentService::listUpcoming(
                $authExt,
                (string) ($args['customer_phone'] ?? '')
            );
        }
        if ($rows === []) {
            return ['ok' => true, 'kind' => 'lookup', 'text' => 'No upcoming appointments found.'];
        }
        $lines = [];
        foreach ($rows as $r) {
            $lines[] = sprintf('#%d %s (%s, %s)', (int) $r['id'], $r['title'], $r['starts_at'], $r['status']);
        }
        return ['ok' => true, 'kind' => 'lookup', 'text' => implode('; ', $lines)];
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execAppointmentCancel(array $args, array $context, string $authExt = ''): array
    {
        if (empty($args['confirmed'])) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Caller confirmation is required before cancelling an appointment.'];
        }
        $rawCallerPhone = self::resolveCallerPhone($context);
        $callerPhone = $authExt === '' ? self::verifiedCallablePhone($rawCallerPhone) : '';
        if ($authExt === '' && $callerPhone === '') {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Permission denied: verified caller identity is required to cancel an appointment.'];
        }
        $ownerPhone = $authExt === '' ? $callerPhone : '';
        $res = AppointmentService::cancel((int) ($args['id'] ?? 0), $ownerPhone, $authExt);
        if (empty($res['ok'])) {
            return ['ok' => false, 'kind' => 'action', 'text' => (string) ($res['error'] ?? 'Appointment not found.')];
        }
        return ['ok' => true, 'kind' => 'action', 'text' => 'Appointment cancelled.'];
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execFindPerson(string $query): array
    {
        if ($query === '') {
            return ['ok' => false, 'kind' => 'lookup', 'text' => 'Missing search query.'];
        }
        $like = '%' . addcslashes($query, '%_\\') . '%';
        $st = getDB()->prepare(
            "SELECT extension, full_name, role FROM sys_users
             WHERE is_active = 1 AND extension IS NOT NULL AND extension <> ''
               AND (full_name LIKE ? OR extension LIKE ? OR role LIKE ?)
             ORDER BY full_name ASC LIMIT 5"
        );
        $st->execute([$like, $like, $like]);
        $lines = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) {
            $lines[] = sprintf('%s (ext %s, %s)', $u['full_name'], $u['extension'], $u['role']);
        }
        [$contacts] = PhonebookService::search($query, 5, 0);
        foreach ($contacts as $c) {
            $num = $c['phone_work'] ?: ($c['phone_mobile'] ?: $c['phone_other']);
            if ($num !== '') {
                $company = trim((string) ($c['company'] ?? ''));
                $subExt = trim((string) ($c['sub_extension'] ?? ''));
                $head = $c['display_name'] . ($company !== '' && strcasecmp($company, (string) $c['display_name']) !== 0 ? " [{$company}]" : '');
                $tail = $subExt !== '' ? "{$num}, sub_extension/dtmf: {$subExt}" : $num;
                $lines[] = "{$head} ({$tail})";
            }
        }
        if ($lines === []) {
            return ['ok' => true, 'kind' => 'lookup', 'text' => 'No matching person found.'];
        }
        return ['ok' => true, 'kind' => 'lookup', 'text' => implode('; ', array_slice($lines, 0, 6))];
    }

    /**
     * Aggregates live PJSIP presence across an extension's real endpoints
     * (`{ext}-sip`, `{ext}-webrtc`, `{ext}-mob-webrtc`).
     *
     * @param array<string, string> $statuses
     */
    public static function aggregateEndpointPresence(array $statuses, string $ext): string
    {
        if ($statuses === []) {
            return 'unknown';
        }
        $own = AsteriskHelper::endpointStatuses($statuses, $ext);
        $raw = array_values(array_filter([
            $own['sip'],
            $own['webrtc'],
            $own['mobile'],
        ], static fn (?string $s): bool => $s !== null && trim($s) !== ''));

        $presence = AsteriskHelper::resolveUserPresence($statuses, $ext, false);
        if ($presence === 'busy') {
            return 'busy';
        }
        foreach ($raw as $st) {
            $lower = strtolower($st);
            if (!str_contains($lower, 'not in use') && (str_contains($lower, 'inuse') || str_contains($lower, 'in use') || str_contains($lower, 'busy') || str_contains($lower, 'on hold'))) {
                return 'busy';
            }
        }
        if ($presence === 'ringing') {
            return 'ringing';
        }
        foreach ($raw as $st) {
            if (str_contains(strtolower($st), 'ring')) {
                return 'ringing';
            }
        }
        if ($presence === 'available') {
            return 'available';
        }
        foreach ($raw as $st) {
            $lower = strtolower($st);
            if (!str_contains($lower, 'unavailable') && str_contains($lower, 'available')) {
                return 'available';
            }
        }
        return 'offline (unavailable)';
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execExtensionState(string $ext): array
    {
        $ext = (string) preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '') {
            return ['ok' => false, 'kind' => 'lookup', 'text' => 'Invalid extension number.'];
        }
        $st = getDB()->prepare('SELECT full_name, is_active, dnd_enabled, call_forward_number FROM sys_users WHERE extension = ? LIMIT 1');
        $st->execute([$ext]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u || empty($u['is_active'])) {
            return ['ok' => true, 'kind' => 'lookup', 'text' => "Extension {$ext} not found or inactive."];
        }
        if (!empty($u['dnd_enabled'])) {
            return ['ok' => true, 'kind' => 'lookup', 'text' => "{$u['full_name']} ({$ext}): DND enabled."];
        }
        if (!empty($u['call_forward_number'])) {
            return ['ok' => true, 'kind' => 'lookup', 'text' => "{$u['full_name']} ({$ext}): forwarded to {$u['call_forward_number']}."];
        }
        $status = 'unknown';
        try {
            $statuses = self::$pjsipStatusesProvider !== null
                ? (array) (self::$pjsipStatusesProvider)()
                : (class_exists('AsteriskHelper') ? AsteriskHelper::getPJSIPStatuses() : []);
            $status = self::aggregateEndpointPresence($statuses, $ext);
        } catch (\Throwable $e) {
            $status = 'unknown';
        }
        return ['ok' => true, 'kind' => 'lookup', 'text' => "{$u['full_name']} ({$ext}): {$status}."];
    }

    /** @return array{ok: bool, kind: string, text: string, action?: array<string, mixed>} */
    private static function execTransferCall(string $target, string $announce): array
    {
        $clean = (string) preg_replace('/[^0-9]/', '', $target);
        if ($clean === '' || strlen($clean) > 10) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Invalid transfer target.'];
        }
        $st = getDB()->prepare('SELECT extension, full_name FROM sys_users WHERE is_active = 1 AND is_device = 0 AND extension = ? LIMIT 1');
        $st->execute([$clean]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return ['ok' => false, 'kind' => 'action', 'text' => "Extension {$clean} not found or inactive."];
        }
        return [
            'ok' => true,
            'kind' => 'action',
            'text' => "Transferring to {$u['full_name']} ({$clean}).",
            'action' => [
                'type' => 'transfer',
                'target' => $clean,
                'route_id' => 'ext:' . $clean,
                'endpoint' => 'PJSIP/' . $clean . '-sip',
                'announce' => mb_substr($announce, 0, 200),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @return array{ok: bool, kind: string, text: string}
     */
    private static function execLeaveMessage(string $recipient, string $message, array $context): array
    {
        if ($recipient === '' || $message === '') {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Recipient and message are required.'];
        }
        $like = '%' . addcslashes($recipient, '%_\\') . '%';
        $st = getDB()->prepare('SELECT id, extension, full_name, email FROM sys_users WHERE is_active = 1 AND (extension = ? OR full_name LIKE ?) LIMIT 1');
        $st->execute([$recipient, $like]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        $targetLabel = $u ? ($u['full_name'] . ' (' . $u['extension'] . ')') : $recipient;

        $appId = max(1, (int) ($context['app_id'] ?? 1));
        // Always generate a unique 36-char message UUID so it never collides with
        // the main call's ai_requests.call_uuid (CHAR(36) UNIQUE) or another leave_message call.
        $uuid = 'msg-' . bin2hex(random_bytes(16));
        $caller = mb_substr((string) ($context['caller'] ?? ''), 0, 40);
        $callerName = mb_substr((string) ($context['caller_name'] ?? ''), 0, 80);
        $safeMessage = PrivacyService::redactTranscriptIfEnabled($message);

        getDB()->prepare(
            'INSERT INTO ai_requests (app_id, call_uuid, caller, caller_name, intent_id, intent_name, transcript, score)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $appId,
            $uuid,
            $caller,
            $callerName,
            'leave_message',
            mb_substr('Message: ' . $targetLabel, 0, 100),
            mb_substr($safeMessage, 0, 2000),
            1.0,
        ]);

        if ($u && !empty($u['email'])) {
            try {
                $lang = MailTemplateService::systemLanguage();
                $domain = (function_exists('getSystemSetting') ? (string) getSystemSetting('pjsip_external_domain', '') : '')
                    ?: (function_exists('portalEnv') ? (string) portalEnv('PORTAL_DOMAIN', gethostname() ?: 'localhost') : (gethostname() ?: 'localhost'));
                MailTemplateService::send('ai_request', (string) $u['email'], $lang, [
                    'request' => 'Message for ' . $targetLabel,
                    'caller' => trim($callerName . ' ' . $caller),
                    'caller_name' => $callerName,
                    'caller_number' => $caller,
                    'transcript' => $safeMessage,
                    'app' => 'AI Assistant',
                    'date' => formatDateTime(),
                    'portal_link' => 'https://' . $domain . '/ai-agent',
                ]);
            } catch (\Throwable $e) {
            }
        }
        return ['ok' => true, 'kind' => 'action', 'text' => "Message saved for {$targetLabel}."];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, kind: string, text: string}
     */
    private static function execReminderCreate(array $args, string $kind): array
    {
        $res = ReminderService::create([
            'extension' => (string) ($args['extension'] ?? ''),
            'kind' => $kind,
            'remind_at' => (string) ($args['remind_at'] ?? ''),
            'message' => (string) ($args['message'] ?? ''),
            'recurrence' => (string) ($args['recurrence'] ?? 'none'),
        ]);
        if (empty($res['ok'])) {
            return ['ok' => false, 'kind' => 'action', 'text' => (string) ($res['error'] ?? 'Could not create reminder.')];
        }
        return ['ok' => true, 'kind' => 'action', 'text' => sprintf('Scheduled %s #%d for %s.', $kind, (int) ($res['id'] ?? 0), (string) ($args['remind_at'] ?? ''))];
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execReminderList(string $ext): array
    {
        $ext = (string) preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '') {
            return ['ok' => false, 'kind' => 'lookup', 'text' => 'Missing extension.'];
        }
        $rows = array_values(array_filter(
            ReminderService::listForUser(null, false, $ext),
            static fn (array $r): bool => $r['extension'] === $ext && $r['status'] === 'pending'
        ));
        if ($rows === []) {
            return ['ok' => true, 'kind' => 'lookup', 'text' => "No pending reminders for extension {$ext}."];
        }
        $lines = array_map(
            static fn (array $r): string => sprintf('#%d %s at %s: %s', (int) $r['id'], $r['kind'], $r['remind_at'], $r['message']),
            array_slice($rows, 0, 5)
        );
        return ['ok' => true, 'kind' => 'lookup', 'text' => implode('; ', $lines)];
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execReminderCancel(int $id, string $callerExt = ''): array
    {
        if ($id <= 0) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Pending reminder not found.'];
        }
        if ($callerExt === '') {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Permission denied: caller extension is required.'];
        }
        $st = getDB()->prepare('SELECT extension FROM ai_reminders WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $ownerExt = (string) ($st->fetchColumn() ?: '');
        if ($ownerExt !== '' && $ownerExt !== $callerExt) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Permission denied: you can only cancel your own reminders.'];
        }
        if (!ReminderService::cancel($id, null, true)) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Pending reminder not found.'];
        }
        return ['ok' => true, 'kind' => 'action', 'text' => "Reminder #{$id} cancelled."];
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execSetDnd(string $ext, bool $enabled): array
    {
        $ext = (string) preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '') {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Invalid extension.'];
        }
        $db = getDB();
        $ownTransaction = !$db->inTransaction();
        $pendingRow = null;
        $userId = 0;
        if ($ownTransaction) {
            $db->beginTransaction();
        }
        try {
            $st = $db->prepare('SELECT id, dnd_enabled FROM sys_users WHERE extension = ? AND is_active = 1 LIMIT 1 FOR UPDATE');
            $st->execute([$ext]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                if ($ownTransaction) {
                    $db->rollBack();
                }
                return ['ok' => false, 'kind' => 'action', 'text' => "Extension {$ext} not found."];
            }
            $userId = (int) $row['id'];
            $result = MyPhoneRepository::setDnd($userId, $enabled, (bool) $row['dnd_enabled']);
            if ($result['changed'] && function_exists('markPendingSync')) {
                $queueWasEmpty = $ownTransaction && !$db->query('SELECT 1 FROM sys_pending_sync LIMIT 1')->fetchColumn();
                markPendingSync('general_dialplan', 'extension', $ext, 'AI Tool: DND ' . ($enabled ? 'on' : 'off'), 'update', null);
                if ($queueWasEmpty) {
                    $ps = $db->prepare("SELECT id, revision FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_type = 'extension' AND entity_id = ?");
                    $ps->execute([$ext]);
                    $pendingRow = $ps->fetch(PDO::FETCH_ASSOC) ?: null;
                }
            }
            if ($ownTransaction) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction) {
                try {
                    $db->rollBack();
                } catch (PDOException) {
                    // InnoDB may already have rolled back after a deadlock.
                }
            }
            throw $e;
        }
        if ($ownTransaction && is_array($pendingRow)) {
            self::applyIsolatedDialplanSync((int) $pendingRow['id'], (int) $pendingRow['revision'], $userId, false);
        }
        return ['ok' => true, 'kind' => 'action', 'text' => sprintf('DND %s for extension %s.', $enabled ? 'enabled' : 'disabled', $ext)];
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execSetForward(string $ext, string $target): array
    {
        $ext = (string) preg_replace('/[^0-9]/', '', $ext);
        $cleanTarget = substr((string) preg_replace('/[^0-9+*#]/', '', $target), 0, 32);
        if ($ext === '') {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Invalid extension.'];
        }
        $db = getDB();
        $ownTransaction = !$db->inTransaction();
        $pendingRow = null;
        $userId = 0;
        if ($ownTransaction) {
            $db->beginTransaction();
        }
        try {
            $st = $db->prepare('SELECT id, call_forward_number FROM sys_users WHERE extension = ? AND is_active = 1 LIMIT 1 FOR UPDATE');
            $st->execute([$ext]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                if ($ownTransaction) {
                    $db->rollBack();
                }
                return ['ok' => false, 'kind' => 'action', 'text' => "Extension {$ext} not found."];
            }
            $userId = (int) $row['id'];
            $newVal = $cleanTarget !== '' ? $cleanTarget : null;
            $prevRaw = $row['call_forward_number'] ?? null;
            $prevVal = ($prevRaw !== null && $prevRaw !== '') ? (string) $prevRaw : null;
            $changed = ($prevVal !== $newVal);
            if ($changed) {
                $db->prepare('UPDATE sys_users SET call_forward_number = ? WHERE id = ?')->execute([$newVal, $userId]);
                if (function_exists('markPendingSync')) {
                    $queueWasEmpty = $ownTransaction && !$db->query('SELECT 1 FROM sys_pending_sync LIMIT 1')->fetchColumn();
                    markPendingSync('general_dialplan', 'extension', $ext, 'AI Tool: call forward ' . ($cleanTarget !== '' ? $cleanTarget : 'cleared'), 'update', null);
                    if ($queueWasEmpty) {
                        $ps = $db->prepare("SELECT id, revision FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_type = 'extension' AND entity_id = ?");
                        $ps->execute([$ext]);
                        $pendingRow = $ps->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                }
            }
            if ($ownTransaction) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction) {
                try {
                    $db->rollBack();
                } catch (PDOException) {
                    // InnoDB may already have rolled back after a deadlock.
                }
            }
            throw $e;
        }
        if ($ownTransaction && is_array($pendingRow)) {
            self::applyIsolatedDialplanSync((int) $pendingRow['id'], (int) $pendingRow['revision'], $userId, true);
        }
        return ['ok' => true, 'kind' => 'action', 'text' => $cleanTarget !== ''
            ? "Call forwarding for {$ext} set to {$cleanTarget}."
            : "Call forwarding cleared for {$ext}."];
    }

    private static function applyIsolatedDialplanSync(int $pendingId, int $revision, int $userId, bool $refreshAllLamps): void
    {
        if (getenv('AIPBX_NO_ASTERISK') === '1') {
            return;
        }
        PortalHooks::emit('dialplan.isolated_general_sync', [
            'pending_id' => $pendingId,
            'revision' => $revision,
            'user_id' => $userId,
            'source' => 'AI Tool',
            'refresh_lamps' => $refreshAllLamps,
        ]);
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execQueuePause(string $ext, bool $paused, string $reason): array
    {
        $ext = (string) preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '') {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Invalid extension.'];
        }
        $st = getDB()->prepare('SELECT id FROM sys_users WHERE extension = ? AND is_active = 1 LIMIT 1');
        $st->execute([$ext]);
        if (!$st->fetchColumn()) {
            return ['ok' => false, 'kind' => 'action', 'text' => "Extension {$ext} not found."];
        }
        $cleanReason = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F"\\\\;]/', '', $reason)), 0, 64);
        if ($cleanReason === '') {
            $cleanReason = 'Break';
        }
        if ($paused) {
            QueueHelper::pauseMember($ext, $cleanReason);
            return ['ok' => true, 'kind' => 'action', 'text' => "Extension {$ext} paused ({$cleanReason})."];
        }
        QueueHelper::unpauseMember($ext);
        return ['ok' => true, 'kind' => 'action', 'text' => "Extension {$ext} unpaused."];
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execMyMissedCalls(string $ext): array
    {
        $ext = (string) preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '') {
            return ['ok' => false, 'kind' => 'lookup', 'text' => 'Invalid extension.'];
        }
        $rows = MyPhoneRepository::getRecentCalls($ext, 'missed', null, 5);
        if ($rows === []) {
            return ['ok' => true, 'kind' => 'lookup', 'text' => "No recent missed calls for {$ext}."];
        }
        $lines = array_map(
            static fn (array $r): string => trim((string) ($r['party_name'] ?? '') . ' ' . ($r['party'] ?? '')) . ' at ' . ($r['calldate'] ?? ''),
            array_slice($rows, 0, 5)
        );
        return ['ok' => true, 'kind' => 'lookup', 'text' => implode('; ', $lines)];
    }

    /** @return array{ok: bool, kind: string, text: string} */
    private static function execMyVoicemails(string $ext): array
    {
        $ext = (string) preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '') {
            return ['ok' => false, 'kind' => 'lookup', 'text' => 'Invalid extension.'];
        }
        $msgs = VoicemailService::getVoicemailMessages($ext);
        if ($msgs === []) {
            return ['ok' => true, 'kind' => 'lookup', 'text' => "No voicemails for {$ext}."];
        }
        $lines = [];
        foreach (array_slice($msgs, 0, 5) as $m) {
            $from = (string) ($m['callerid'] ?? 'Unknown');
            $txt = trim((string) ($m['transcript'] ?? ''));
            $lines[] = $txt !== '' ? "{$from}: {$txt}" : "{$from} ({$m['duration']}s)";
        }
        return ['ok' => true, 'kind' => 'lookup', 'text' => sprintf('%d voicemail(s): %s', count($msgs), implode('; ', $lines))];
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $context
     * @return array{ok: bool, kind: string, text: string}
     */
    private static function execSendDtmf(array $args, array $context): array
    {
        $digits = (string) preg_replace('/[^0-9*#ABCDwW]/', '', (string) ($args['digits'] ?? ''));
        if ($digits === '' || strlen($digits) > 32) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Invalid DTMF digits.'];
        }
        $callUuid = trim((string) ($context['call_uuid'] ?? ''));
        if ($callUuid === '') {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Missing active call UUID.'];
        }
        $pauseMs = max(50, min(500, (int) ($args['pause_ms'] ?? 100)));
        $res = self::postLocalAiService('/v1/ari/dtmf', [
            'call_uuid' => $callUuid,
            'digits' => $digits,
            'between' => $pauseMs,
            'duration' => 100,
        ]);
        if (empty($res['ok'])) {
            return ['ok' => false, 'kind' => 'action', 'text' => (string) ($res['error'] ?? 'Could not send DTMF.')];
        }
        return ['ok' => true, 'kind' => 'action', 'text' => "Sent DTMF digits: {$digits}"];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, kind: string, text: string}
     */
    private static function execCollectDtmf(array $args): array
    {
        $maxDigits = max(1, min(32, (int) ($args['max_digits'] ?? 11)));
        $timeoutSec = max(2, min(20, (int) ($args['timeout_sec'] ?? 8)));
        $terminator = substr(preg_replace('/[^0-9*#]/', '', (string) ($args['terminator'] ?? '#')) ?? '#', 0, 1);
        return [
            'ok' => true,
            'kind' => 'lookup',
            'text' => "DTMF collector ready (max_digits={$maxDigits}, timeout={$timeoutSec}s, terminator={$terminator}). Live calls handle this on AudioSocket.",
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $context
     * @return array{ok: bool, kind: string, text: string, action?: array<string, mixed>}
     */
    private static function execDialAndNavigate(array $args, array $context): array
    {
        $rawTarget = trim((string) ($args['target_number'] ?? ''));
        if (strpbrk($rawTarget, '*#') !== false) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Invalid target_number.'];
        }
        $plus = str_starts_with($rawTarget, '+') ? '+' : '';
        $digits = (string) preg_replace('/[^0-9]/', '', $rawTarget);
        $target = $plus . $digits;
        if (strlen($digits) < 2 || strlen($digits) > 20) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Invalid target_number.'];
        }
        $requesterExt = (string) preg_replace('/[^0-9]/', '', (string) ($args['requester_ext'] ?? ($context['auth_ext'] ?? '')));
        if ($requesterExt === '' || strlen($requesterExt) > 10) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Valid requester_ext is required to transfer or call back.'];
        }
        $st = getDB()->prepare(
            'SELECT outbound_group, permission_group_id FROM sys_users
             WHERE extension = ? AND is_active = 1 AND is_device = 0 LIMIT 1'
        );
        $st->execute([$requesterExt]);
        $reqUser = $st->fetch(PDO::FETCH_ASSOC);
        if (!$reqUser) {
            return ['ok' => false, 'kind' => 'action', 'text' => 'Requester extension not found or inactive.'];
        }
        $outGroup = max(1, (int) ($reqUser['outbound_group'] ?? 1));
        $outboundContext = $outGroup > 1 ? "from-internal-g{$outGroup}" : 'from-internal-pbx';
        $permGroupId = max(0, (int) ($reqUser['permission_group_id'] ?? 0));

        $targetDtmf = (string) preg_replace('/[^0-9*#ABCDwW,]/', '', (string) ($args['target_dtmf'] ?? ''));
        $goal = trim(mb_substr((string) ($args['goal'] ?? ''), 0, 200));
        $mode = in_array((string) ($args['mode'] ?? ''), ['wait', 'callback'], true) ? (string) $args['mode'] : 'callback';
        $payload = [
            'target_number' => $target,
            'requester_ext' => $requesterExt,
            'outbound_context' => $outboundContext,
            'permission_group_id' => $permGroupId,
            'target_dtmf' => $targetDtmf,
            'goal' => $goal,
            'mode' => $mode,
            'app_id' => max(0, (int) ($context['app_id'] ?? 0)),
            'call_uuid' => trim((string) ($context['call_uuid'] ?? '')),
        ];
        $res = self::postLocalAiService('/v1/outbound/navigate', $payload, 6.0);
        if (empty($res['ok'])) {
            return ['ok' => false, 'kind' => 'action', 'text' => (string) ($res['error'] ?? 'Could not start outbound navigation call.')];
        }
        $jobId = (string) ($res['job_id'] ?? '');
        $msg = (string) ($res['message'] ?? "Dialing {$target} and navigating for {$requesterExt} (job {$jobId}, mode={$mode}).");
        return ['ok' => true, 'kind' => 'action', 'text' => $msg];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function postLocalAiService(string $path, array $payload, float $timeout = 3.0): array
    {
        return LocalAiService::postJson($path, $payload, max(1, (int) ceil($timeout)));
    }
}
