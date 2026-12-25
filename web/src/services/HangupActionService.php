<?php
require_once __DIR__ . '/../internal_numbers.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';
/**
 * Hangup action (call ending) service
 */

class HangupActionService {
    /** Every routing domain whose generator calls buildDestinationLines('hangup'). */
    private const DEST_DOMAINS = [
        'inbound_dialplan', 'ivrs', 'time_conditions', 'ring_groups',
        'widgets', 'parking', 'ai_apps', 'general_dialplan', 'internal_numbers',
    ];

    private static function markDestinationsPending($actionId, string $label, string $action): void
    {
        $uid = $_SESSION['user_id'] ?? null;
        foreach (self::DEST_DOMAINS as $domain) {
            markPendingSync($domain, 'hangup_action', $actionId, $label, $action, $uid);
        }
    }

    public static function saveHangupAction($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $action_id = intval($data['hangup_id'] ?? $data['action_id'] ?? 0);
            $action_key = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($data['action_key'] ?? ''));
            $title = trim($data['title'] ?? '');
            $action_type = trim($data['action_type'] ?? 'hangup');
            if (!in_array($action_type, ['hangup', 'busy', 'congestion', 'announcement', 'ring_forever', 'silent_wait'], true)) {
                $action_type = 'hangup';
            }
            $announcement_id = !empty($data['announcement_id']) ? intval($data['announcement_id']) : null;

            if (empty($action_key) || empty($title)) {
                throw new \Exception(t('srv_hangup.err_required'));
            }

            $internal_number = internalNumberSanitize($data['internal_number'] ?? '');
            $old_number = (string) (DBHelper::fetchColumn(
                "SELECT internal_number FROM pbx_hangup_actions WHERE id = ?", [$action_id]
            ) ?? '');
            assertInternalNumberAvailable($internal_number, 'hangup', $action_id);
            $number_column = $internal_number !== '' ? $internal_number : null;

            $db = getDB();
            $is_new = ($action_id <= 0);
            if ($action_id > 0) {
                $stmt = $db->prepare("UPDATE pbx_hangup_actions SET title = ?, action_type = ?, announcement_id = ?, internal_number = ? WHERE id = ?");
                $stmt->execute([$title, $action_type, $announcement_id, $number_column, $action_id]);
            } else {
                $stmt = $db->prepare("INSERT INTO pbx_hangup_actions (action_key, title, action_type, announcement_id, internal_number) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$action_key, $title, $action_type, $announcement_id, $number_column]);
                $action_id = $db->lastInsertId();
            }
            // The 'hangup' branch of buildDestinationLines() reads this table across
            // every routing domain (and SyncInternalNumbers for direct hangup numbers).
            $action = $is_new ? 'create' : 'update';
            self::markDestinationsPending($action_id, "Hangup action: {$title}", $action);
            return sprintf(t('srv_hangup.saved'), $title);
        });
    }

    public static function deleteHangupAction($hangup_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function () use ($hangup_id) {
            $action_id = intval($hangup_id);
            if ($action_id > 0) {
                $db = getDB();
                $action_key = (string) (DBHelper::fetchColumn("SELECT action_key FROM pbx_hangup_actions WHERE id = ?", [$action_id]) ?? '');
                if (in_array($action_key, ['hangup', 'busy', 'congestion'], true)) {
                    throw new \Exception(t('common.action_failed'));
                }
                if ($action_key !== '') {
                    $refs = \PBX\Destinations\DestinationRegistry::usageCount('hangup', $action_key);
                    if ($refs > 0) {
                        throw new \Exception(t('srv_tc.err_in_use'));
                    }
                }
                $title = DBHelper::fetchColumn("SELECT title FROM pbx_hangup_actions WHERE id = ?", [$action_id]);
                $stmt = $db->prepare("DELETE FROM pbx_hangup_actions WHERE id = ? AND action_key NOT IN ('hangup', 'busy', 'congestion')");
                $stmt->execute([$action_id]);
                if ($stmt->rowCount() === 0) {
                    throw new \Exception(t('common.not_found'));
                }
                $label = "Hangup action: " . ($title ?: $action_id) . " (deleted)";
                self::markDestinationsPending($action_id, $label, 'delete');
                return t('srv_hangup.deleted');
            }
            return '';
        });
    }
}
