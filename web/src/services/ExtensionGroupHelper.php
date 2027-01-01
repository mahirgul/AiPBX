<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/internal_numbers.php';
require_once dirname(__DIR__) . '/pending_sync.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';

use PBX\Destinations\DestinationRegistry;

/**
 * Shared member-list normalization, internal-number validation, status toggle,
 * and reference-guarded deletion helper for extension-group services
 * (`PagingService` and `VoicemailBlastService`).
 */
final class ExtensionGroupHelper
{
    /** @return list<string> */
    public static function decodeMembers(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        return self::normalizeMembers($decoded);
    }

    /** @return list<string> */
    public static function normalizeMembers(mixed $raw): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            if ($trimmed[0] === '[') {
                $decoded = json_decode($trimmed, true);
                $items = is_array($decoded) ? $decoded : [];
            } else {
                $items = preg_split('/[\s,;]+/', $trimmed) ?: [];
            }
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return [];
        }

        $out = [];
        foreach ($items as $entry) {
            $ext = preg_replace('/[^0-9]/', '', trim((string) $entry));
            if ($ext !== '') {
                $out[$ext] = $ext;
            }
        }
        return array_values($out);
    }

    public static function validateOptionalInternalNumber(string $rawInternal, string $source, int $id): string
    {
        $trimmed = trim($rawInternal);
        $internalNumber = internalNumberSanitize($trimmed);
        if ($trimmed !== '' && $internalNumber === '') {
            throw new \Exception(sprintf(t('internal_number.err_length'), $trimmed));
        }
        if ($internalNumber !== '') {
            assertInternalNumberAvailable($internalNumber, $source, $id);
            internalNumberValidate($internalNumber, $source, $id);
        }
        return $internalNumber;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    public static function toggleGroupStatus(
        string $table,
        ?array $row,
        int $id,
        string $syncDomain,
        string $entityType,
        string $csrfToken
    ): array {
        return PBXHelper::handleAction($csrfToken, static function () use ($table, $row, $id, $syncDomain, $entityType) {
            if ($id <= 0 || !$row) {
                throw new \Exception(t('common.not_found'));
            }
            $newStatus = ((int) $row['is_active'] === 1) ? 0 : 1;
            $stmt = getDB()->prepare("UPDATE {$table} SET is_active = ? WHERE id = ?");
            $stmt->execute([$newStatus, $id]);

            $label = !empty($row['internal_number']) ? "{$row['name']} ({$row['internal_number']})" : (string) $row['name'];
            markPendingSync($syncDomain, $entityType, $id, $label, 'update', $_SESSION['user_id'] ?? null);
            markPendingSync('internal_numbers', $entityType, $id, $label, 'update', $_SESSION['user_id'] ?? null);

            $statusText = $newStatus === 1 ? t('common.active') : t('common.passive');
            return sprintf(t('common.status_set_apply'), $statusText);
        });
    }

    /**
     * @param (callable(int): ?array<string, mixed>) $fetchGroup
     * @return array<string, mixed>
     */
    public static function deleteGroupIfUnused(
        string $table,
        callable $fetchGroup,
        int $id,
        string $destType,
        string $syncDomain,
        string $fallbackLabelPrefix,
        string $refDidsKey,
        string $refDestKey,
        string $errInUseKey,
        string $deletedKey,
        string $csrfToken
    ): array {
        return PBXHelper::handleAction($csrfToken, static function () use (
            $table,
            $fetchGroup,
            $id,
            $destType,
            $syncDomain,
            $fallbackLabelPrefix,
            $refDidsKey,
            $refDestKey,
            $errInUseKey,
            $deletedKey
        ) {
            $db = getDB();
            $refs = [];

            $dids = $db->prepare('SELECT did_number FROM pbx_dids WHERE dest_type = ? AND dest_id = ?');
            $dids->execute([$destType, (string) $id]);
            if ($didList = $dids->fetchAll(PDO::FETCH_COLUMN)) {
                $refs[] = t($refDidsKey) . ' (' . implode(', ', $didList) . ')';
            }

            $count = DestinationRegistry::usageCount($destType, (string) $id, ['pbx_dids' => null]);
            if ($count > 0) {
                $refs[] = sprintf(t($refDestKey), $count);
            }

            if (!empty($refs)) {
                throw new \Exception(sprintf(t($errInUseKey), implode(', ', $refs)));
            }

            $row = $fetchGroup($id);
            $label = $row
                ? (!empty($row['internal_number']) ? "{$row['name']} ({$row['internal_number']})" : (string) $row['name'])
                : "{$fallbackLabelPrefix} #{$id}";

            $del = $db->prepare("DELETE FROM {$table} WHERE id = ?");
            $del->execute([$id]);

            markPendingSync($syncDomain, $destType, $id, $label, 'delete', $_SESSION['user_id'] ?? null);
            markPendingSync('internal_numbers', $destType, $id, $label, 'delete', $_SESSION['user_id'] ?? null);

            return t($deletedKey);
        });
    }
}
