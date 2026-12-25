<?php

declare(strict_types=1);

/**
 * Appointment scheduling and calendar clash detection for Voice AI agents and portal tools.
 * Strictly lower-triangular: depends only on getDB().
 */
final class AppointmentService
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_COMPLETED = 'completed';

    /**
     * Validate start datetime and duration, returning [startSql, endSql].
     *
     * @return array{0: string, 1: string}
     */
    public static function parseSlot(string $startsAt, int $durationMinutes = 30): array
    {
        $raw = trim($startsAt);
        if ($raw === '') {
            throw new \InvalidArgumentException('Start date/time is required (YYYY-MM-DD HH:MM).');
        }
        $duration = max(5, min(480, $durationMinutes));
        try {
            $start = new \DateTimeImmutable($raw);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Invalid date/time format; use YYYY-MM-DD HH:MM.');
        }
        $end = $start->modify("+{$duration} minutes");
        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    /**
     * Find active appointments overlapping [startsAt, endsAt).
     *
     * @return list<array<string, mixed>>
     */
    public static function findClashes(
        string $startsAt,
        string $endsAt,
        string $extension = '',
        int $excludeId = 0,
        bool $forUpdate = false
    ): array {
        $sql = "SELECT id, title, customer_name, customer_phone, assigned_extension, starts_at, ends_at, status
                FROM pbx_appointments
                WHERE status IN ('scheduled', 'confirmed')
                  AND starts_at < ?
                  AND ends_at > ?";
        $params = [$endsAt, $startsAt];
        $ext = preg_replace('/[^0-9]/', '', $extension) ?? '';
        if ($ext !== '') {
            $sql .= ' AND assigned_extension = ?';
            $params[] = $ext;
        }
        if ($excludeId > 0) {
            $sql .= ' AND id != ?';
            $params[] = $excludeId;
        }
        $sql .= ' ORDER BY starts_at ASC';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $st = getDB()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Return available time slots on a given YYYY-MM-DD date.
     *
     * @return array{date: string, duration_minutes: int, booked_count: int, available_slots: list<string>}
     */
    public static function checkAvailability(
        string $dateYmd,
        int $durationMinutes = 30,
        string $extension = '',
        int $workStartHour = 9,
        int $workEndHour = 18
    ): array {
        $dateYmd = trim($dateYmd);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd)) {
            throw new \InvalidArgumentException('Date must be in YYYY-MM-DD format.');
        }
        $duration = max(15, min(240, $durationMinutes));
        $dayStart = new \DateTimeImmutable(sprintf('%s %02d:00:00', $dateYmd, max(0, min(23, $workStartHour))));
        $dayEnd = new \DateTimeImmutable(sprintf('%s %02d:00:00', $dateYmd, max(1, min(24, $workEndHour))));
        if ($dayEnd <= $dayStart) {
            throw new \InvalidArgumentException('Work end hour must be after start hour.');
        }

        $booked = self::findClashes($dayStart->format('Y-m-d H:i:s'), $dayEnd->format('Y-m-d H:i:s'), $extension);
        $slots = [];
        $cursor = $dayStart;
        while (($slotEnd = $cursor->modify("+{$duration} minutes")) <= $dayEnd) {
            $sStr = $cursor->format('Y-m-d H:i:s');
            $eStr = $slotEnd->format('Y-m-d H:i:s');
            $clashes = false;
            foreach ($booked as $b) {
                if ((string) $b['starts_at'] < $eStr && (string) $b['ends_at'] > $sStr) {
                    $clashes = true;
                    break;
                }
            }
            if (!$clashes) {
                $slots[] = $cursor->format('H:i');
            }
            $cursor = $slotEnd;
        }

        return [
            'date' => $dateYmd,
            'duration_minutes' => $duration,
            'booked_count' => count($booked),
            'available_slots' => $slots,
        ];
    }

    /**
     * Book an appointment atomically with clash detection.
     *
     * @param array<string, mixed> $data
     * @return array{ok: bool, appointment?: array<string, mixed>, clashes?: list<array<string, mixed>>, error?: string}
     */
    public static function book(array $data): array
    {
        $title = trim(mb_substr((string) ($data['title'] ?? ''), 0, 160));
        $customerName = trim(mb_substr((string) ($data['customer_name'] ?? ''), 0, 120));
        $customerPhone = trim(mb_substr((string) ($data['customer_phone'] ?? ''), 0, 40));
        $ext = preg_replace('/[^0-9]/', '', (string) ($data['assigned_extension'] ?? '')) ?? '';
        $notes = trim((string) ($data['notes'] ?? ''));
        $source = trim(mb_substr((string) ($data['source'] ?? 'ai_voice'), 0, 32)) ?: 'ai_voice';
        $duration = (int) ($data['duration_minutes'] ?? 30);

        if ($title === '' && $customerName === '') {
            return ['ok' => false, 'error' => 'Appointment title or customer name is required.'];
        }
        if ($title === '') {
            $title = 'Appointment: ' . $customerName;
        }
        try {
            [$startsAt, $endsAt] = self::parseSlot((string) ($data['starts_at'] ?? ''), $duration);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $db = getDB();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $clashes = self::findClashes($startsAt, $endsAt, $ext, 0, true);
            if ($clashes !== []) {
                if ($startedTx) {
                    $db->rollBack();
                }
                return [
                    'ok' => false,
                    'error' => 'Requested time slot conflicts with an existing appointment.',
                    'clashes' => $clashes,
                ];
            }

            $now = date('Y-m-d H:i:s');
            $st = $db->prepare(
                'INSERT INTO pbx_appointments
                 (title, customer_name, customer_phone, assigned_extension, starts_at, ends_at, status, notes, source, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $title,
                $customerName,
                $customerPhone,
                $ext,
                $startsAt,
                $endsAt,
                self::STATUS_SCHEDULED,
                $notes !== '' ? $notes : null,
                $source,
                $now,
                $now,
            ]);
            $id = (int) $db->lastInsertId();
            if ($startedTx) {
                $db->commit();
            }
            return [
                'ok' => true,
                'appointment' => [
                    'id' => $id,
                    'title' => $title,
                    'customer_name' => $customerName,
                    'customer_phone' => $customerPhone,
                    'assigned_extension' => $ext,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => self::STATUS_SCHEDULED,
                ],
            ];
        } catch (\Throwable $e) {
            if ($startedTx) {
                try {
                    $db->rollBack();
                } catch (\Throwable $ignored) {
                }
            }
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> */
    public static function listUpcoming(string $extension = '', string $customerPhone = '', int $limit = 10): array
    {
        $sql = "SELECT id, title, customer_name, customer_phone, assigned_extension, starts_at, ends_at, status
                FROM pbx_appointments
                WHERE status IN ('scheduled', 'confirmed')
                  AND ends_at >= NOW()";
        $params = [];
        $ext = preg_replace('/[^0-9]/', '', $extension) ?? '';
        if ($ext !== '') {
            $sql .= ' AND assigned_extension = ?';
            $params[] = $ext;
        }
        $phone = trim($customerPhone);
        if ($phone !== '') {
            $sql .= ' AND customer_phone = ?';
            $params[] = $phone;
        }
        $sql .= ' ORDER BY starts_at ASC LIMIT ' . max(1, min(50, $limit));
        $st = getDB()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array{ok: bool, error?: string} */
    public static function cancel(int $id, string $customerPhone = '', string $assignedExtension = ''): array
    {
        if ($id <= 0) {
            return ['ok' => false, 'error' => 'Invalid appointment ID.'];
        }
        $sql = "UPDATE pbx_appointments SET status = 'cancelled', updated_at = NOW() WHERE id = ? AND status IN ('scheduled', 'confirmed')";
        $params = [$id];
        $phone = trim($customerPhone);
        if ($phone !== '') {
            $sql .= ' AND customer_phone = ?';
            $params[] = $phone;
        }
        $ext = preg_replace('/[^0-9]/', '', $assignedExtension) ?? '';
        if ($ext !== '') {
            $sql .= ' AND assigned_extension = ?';
            $params[] = $ext;
        }
        $st = getDB()->prepare($sql);
        $st->execute($params);
        if ($st->rowCount() < 1) {
            return ['ok' => false, 'error' => 'Active appointment not found.'];
        }
        return ['ok' => true];
    }

    /** @return array{ok: bool, error?: string} */
    public static function confirm(int $id): array
    {
        if ($id <= 0) {
            return ['ok' => false, 'error' => 'Invalid appointment ID.'];
        }
        $st = getDB()->prepare("UPDATE pbx_appointments SET status = 'confirmed', updated_at = NOW() WHERE id = ? AND status = 'scheduled'");
        $st->execute([$id]);
        if ($st->rowCount() < 1) {
            return ['ok' => false, 'error' => 'Scheduled appointment not found.'];
        }
        return ['ok' => true];
    }
}
