<?php
/**
 * Feature Code (Star Code) Service
 */

class FeatureCodeService {
    /**
     * This page supports EDITING only (no new feature codes can be added —
     * the behaviour itself is fixed, only the code/title/roles can change).
     * It used to be embedded in feature_codes.php; moved here during the MVC
     * migration (2026-08-22), logic UNCHANGED.
     */
    public static function saveFeatureCode($data, array $valid_role_keys) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data, $valid_role_keys) {
            $id = intval($data['feature_id'] ?? 0);
            $title = trim($data['title'] ?? '');
            $code = trim($data['code'] ?? '');
            $raw_roles = $data['allowed_roles'] ?? [];
            if (is_array($raw_roles)) {
                $roles_in = array_filter(array_map(static fn($v): string => trim((string) $v), $raw_roles));
            } else {
                $roles_in = array_filter(array_map('trim', explode(',', (string) $raw_roles)));
            }
            $roles_in = array_values(array_unique(array_intersect($roles_in, $valid_role_keys)));
            $allowed_roles = !empty($roles_in) ? implode(',', $roles_in) : null;
            $is_active = PBXHelper::boolFlag($data, 'is_active', 0);

            // Normal codes start with '*' (e.g. *78) or '#' (e.g. #9). Codes with a variable parameter (e.g. *81/*80
            // with a queue ID dialed, or #9 with a conference room) start with '_*' or '_#' in Asterisk pattern syntax (e.g. _*81. or _#9.).
            $starts_ok = ($code !== '') && (bool) preg_match('/^_?[*#][0-9A-Za-z*#.!\[\]-]{1,15}$/D', $code);
            if (empty($title) || !$starts_ok) {
                throw new \Exception(t('srv_fc.err_code'));
            }

            $db = getDB();
            $dup = $db->prepare("SELECT id FROM pbx_feature_codes WHERE code = ? AND id != ?");
            $dup->execute([$code, $id]);
            if ($dup->fetchColumn()) {
                throw new \Exception(sprintf(t('srv_fc.err_taken'), $code));
            }

            if ($id > 0) {
                $existing = DBHelper::fetchOne("SELECT feature_key, title, title_is_custom FROM pbx_feature_codes WHERE id = ?", [$id]);
                $feature_key = (string) ($existing['feature_key'] ?? '');
                $prevTitle = (string) ($existing['title'] ?? '');
                $titleIsCustom = (!empty($existing['title_is_custom']) || $title !== $prevTitle) ? 1 : 0;
                $stmt = $db->prepare("UPDATE pbx_feature_codes SET title = ?, title_is_custom = ?, code = ?, allowed_roles = ?, is_active = ? WHERE id = ?");
                $stmt->execute([$title, $titleIsCustom, $code, $allowed_roles, $is_active, $id]);
                $uid = $_SESSION['user_id'] ?? null;
                markPendingSync('featurecodes', 'feature_code', $id, "Feature code: {$title} ({$code})", 'update', $uid);
                if ($feature_key === 'day_night_toggle') {
                    markPendingSync('time_conditions', 'feature_code', $id, "Feature code: {$title} ({$code})", 'update', $uid);
                }
                $displayTitle = class_exists('FeatureCodeRepository')
                    ? FeatureCodeRepository::displayTitle([
                        'feature_key' => $feature_key,
                        'title' => $title,
                        'title_is_custom' => $titleIsCustom,
                    ])
                    : $title;
                return sprintf(t('srv_fc.updated'), $displayTitle);
            }
            return '';
        });
    }

    public static function toggleStatus($feature_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function () use ($feature_id) {
            $id = intval($feature_id);
            if ($id > 0) {
                $row = DBHelper::fetchOne("SELECT title, feature_key FROM pbx_feature_codes WHERE id = ?", [$id]);
                $title = $row['title'] ?? null;
                $feature_key = (string) ($row['feature_key'] ?? '');
                getDB()->prepare("UPDATE pbx_feature_codes SET is_active = NOT is_active WHERE id = ?")->execute([$id]);
                $uid = $_SESSION['user_id'] ?? null;
                $label = "Feature code: " . ($title ?: $id) . " (status changed)";
                markPendingSync('featurecodes', 'feature_code', $id, $label, 'update', $uid);
                if ($feature_key === 'day_night_toggle') {
                    markPendingSync('time_conditions', 'feature_code', $id, $label, 'update', $uid);
                }
                return t('srv_fc.status_updated');
            }
            return '';
        });
    }
}
