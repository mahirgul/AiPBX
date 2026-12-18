<?php
declare(strict_types=1);

/**
 * One durable ledger row per AI engineer chat turn.
 *
 * The row is claimed before the model runs and completed after it answers.
 * A retry with the same turn_id returns the stored response instead of
 * running the model calls again. The same identity is written to the core
 * audit log, with the engineer and model source in the label.
 */

require_once dirname(__DIR__, 3) . '/web/src/audit_log.php';

final class AiEngineerTurn
{
    public const TABLE = 'plg_ai_engineer_turns';

    public static function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Empty when the caller did not supply a usable key. */
    public static function normalizeKey(string $key): string
    {
        $key = trim($key);
        return preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $key) ? $key : '';
    }

    /**
     * Claim a turn. Null means this caller owns it and must finish or fail it.
     * A completed duplicate returns the original response with idempotent=true.
     *
     * @param array{key:string,name:string,source:string} $duty
     * @return array<string, mixed>|null
     */
    public static function begin(string $turnId, string $actionId, string $question, array $duty): ?array
    {
        $db = getDB();

        if ($actionId !== '') {
            $st = $db->prepare('SELECT turn_id FROM ' . self::TABLE . ' WHERE action_id = ? LIMIT 1');
            $st->execute([$actionId]);
            $other = $st->fetchColumn();
            if ($other !== false && (string) $other !== $turnId) {
                throw new \RuntimeException('That action id was already used by another turn.');
            }
        }

        try {
            $st = $db->prepare(
                'INSERT INTO ' . self::TABLE . '
                 (turn_id, action_id, question_hash, engineer_key, engineer_name, model_source,
                  status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, "processing", NOW(), NOW())'
            );
            $st->execute([
                $turnId,
                $actionId !== '' ? $actionId : null,
                hash('sha256', $question),
                (string) $duty['key'],
                (string) $duty['name'],
                (string) $duty['source'],
            ]);
            return null;
        } catch (\PDOException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw new \RuntimeException('The turn ledger could not be written.');
            }

            $st = $db->prepare('SELECT * FROM ' . self::TABLE . ' WHERE turn_id = ? LIMIT 1');
            $st->execute([$turnId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new \RuntimeException('The turn ledger could not be read.');
            }

            if (($row['status'] ?? '') === 'done' && !empty($row['response_json'])) {
                $out = json_decode((string) $row['response_json'], true);
                if (is_array($out)) {
                    $out['turn_id'] = $turnId;
                    $out['action_id'] = $actionId;
                    $out['idempotent'] = true;
                    return $out;
                }
            }
            if (($row['status'] ?? '') === 'processing') {
                throw new \RuntimeException('This turn is still in progress.');
            }
            throw new \RuntimeException('This turn failed before. Ask again as a new turn.');
        }
    }

    /**
     * Complete the turn, store the exact response for a retry, and write the
     * audit row with the engineer and model that actually handled it.
     *
     * @param array<string, mixed> $out
     * @param array{key:string,name:string,source:string} $duty
     */
    public static function finish(string $turnId, array $out, array $duty, string $source): void
    {
        $reviewer = (string) ($out['council']['with'] ?? '');
        $reviewerSource = (string) ($out['_reviewer_source'] ?? '');
        $reviewed = !empty($out['council']['reviewed']) ? 1 : 0;
        $agreed = !empty($out['council']['agreed']) ? 1 : 0;
        $reconciled = !empty($out['council']['reconciled']) ? 1 : 0;

        try {
            $st = getDB()->prepare(
                'UPDATE ' . self::TABLE . '
                 SET status = "done", response_json = ?, engineer_key = ?, engineer_name = ?,
                     model_source = ?, reviewer_name = ?, reviewer_source = ?,
                     council_reviewed = ?, council_agreed = ?, council_reconciled = ?,
                     error_text = NULL, updated_at = NOW()
                 WHERE turn_id = ?'
            );
            $st->execute([
                json_encode($out, JSON_UNESCAPED_UNICODE),
                (string) $duty['key'],
                (string) $duty['name'],
                $source,
                $reviewer,
                $reviewerSource,
                $reviewed,
                $agreed,
                $reconciled,
                $turnId,
            ]);
        } catch (\Throwable $e) {
            // The answer is already produced; a ledger write must not lose it.
        }

        self::audit($turnId, $duty, $source, $out);
    }

    /** @param array{key:string,name:string,source:string} $duty */
    public static function fail(string $turnId, string $error, array $duty): void
    {
        try {
            $st = getDB()->prepare(
                'UPDATE ' . self::TABLE . '
                 SET status = "failed", error_text = ?, engineer_key = ?, engineer_name = ?,
                     model_source = ?, updated_at = NOW()
                 WHERE turn_id = ?'
            );
            $st->execute([
                mb_substr($error, 0, 500),
                (string) $duty['key'],
                (string) $duty['name'],
                (string) $duty['source'],
                $turnId,
            ]);
        } catch (\Throwable $e) {
            // The caller still gets the original error.
        }

        $label = sprintf(
            '%s failed on %s (turn %s): %s',
            (string) $duty['name'],
            self::sourceLabel((string) $duty['source']),
            $turnId,
            mb_substr($error, 0, 160)
        );
        writeAuditLog('ai-engineer', 'turn', $turnId, mb_substr($label, 0, 255),
            'update', $_SESSION['user_id'] ?? null);
    }

    /** @param array<string, mixed> $out */
    private static function audit(string $turnId, array $duty, string $source, array $out): void
    {
        $label = sprintf('%s answered on %s (turn %s)',
            (string) $duty['name'],
            self::sourceLabel($source),
            $turnId);
        if (!empty($out['council']['with'])) {
            $label .= '; reviewed by ' . (string) $out['council']['with'];
        }
        writeAuditLog('ai-engineer', 'turn', $turnId, mb_substr($label, 0, 255),
            'update', $_SESSION['user_id'] ?? null);
    }

    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            'system' => 'the system chain',
            default => $source !== '' ? $source : 'an unknown source',
        };
    }
}
