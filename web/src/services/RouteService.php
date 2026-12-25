<?php
/**
 * Inbound & Outbound Route Service
 */
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../secret_box.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';

class RouteService {
    public static function saveDIDRoute($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $route_id = intval($data['route_id'] ?? 0);
            $raw_did = ltrim(strtoupper(trim($data['did_number'] ?? '')), '_');
            // A leading + stays: carriers such as Twilio deliver the number with it, and a route
            // matches the number exactly as it arrives. It used to be dropped without a word.
            $did_number = (str_starts_with($raw_did, '+') ? '+' : '') . preg_replace('/[^0-9XZN.!]/', '', $raw_did);
            $title = trim($data['title'] ?? '');
            $dest_type = sanitizeDestType($data['dest_type'] ?? 'time_condition');
            $dest_id = trim($data['dest_id'] ?? '');
            $record_call = PBXHelper::boolFlag($data, 'record_call', 0);
            $is_active = PBXHelper::boolFlag($data, 'is_active', 1);
            $language = trim($data['language'] ?? '');
            if ($language !== '' && !in_array($language, getAvailableLanguages(), true)) {
                $language = '';
            }

            if ($did_number === '' || !preg_match('/[0-9XZN]/', $did_number) || empty($title)) {
                throw new \Exception(t('srv_route.err_did'));
            }

            $fax_detect = PBXHelper::boolFlag($data, 'fax_detect', 0);
            $fax_seconds = max(3, min(15, (int) ($data['fax_detect_seconds'] ?? 10)));
            $fax_target = trim((string) ($data['fax_target'] ?? ''));
            if ($fax_target !== '' && preg_match('/^[0-9]{1,32}$/D', $fax_target) !== 1) {
                throw new \Exception(t('did.err_fax_target'));
            }

            $is_new = ($route_id <= 0);
            DBHelper::save('pbx_dids', [
                'id' => $route_id,
                'did_number' => $did_number,
                'title' => $title,
                'dest_type' => $dest_type,
                'dest_id' => $dest_id,
                'record_call' => $record_call,
                'fax_detect' => $dest_type === 'fax' ? 0 : $fax_detect,
                'fax_detect_seconds' => $fax_seconds,
                'fax_target' => $fax_target,
                'language' => $language ?: null,
                'is_active' => $is_active
            ]);

            markPendingSync('inbound_dialplan', 'did_route', $did_number, "Inbound route: {$did_number} ({$title})", $is_new ? 'create' : 'update', $_SESSION['user_id'] ?? null);
            return sprintf(t('srv_route.did_saved'), $did_number);
        });
    }

    public static function deleteDIDRoute($route_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function() use ($route_id) {
            $route_id = intval($route_id);
            $d_row = DBHelper::fetchOne("SELECT did_number, title FROM pbx_dids WHERE id = ?", [$route_id]);
            DBHelper::delete('pbx_dids', 'id', $route_id);
            markPendingSync('inbound_dialplan', 'did_route', $d_row['did_number'] ?? ('id_' . $route_id), "Inbound route: " . ($d_row['did_number'] ?? $route_id) . " (deleted)", 'delete', $_SESSION['user_id'] ?? null);
            return t('srv_route.did_deleted');
        });
    }

    public static function saveOutboundRoute($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $route_id = intval($data['route_id'] ?? 0);
            $route_name = trim($data['route_name'] ?? '');
            $match_pattern = preg_replace('/[^0-9NXZnxz.\[\]_!*#+-]/', '', trim($data['match_pattern'] ?? ''));
            $prepend = cleanRoutePrefix((string)($data['prepend'] ?? ''));
            $append = preg_replace('/[^0-9]/', '', trim($data['append'] ?? ''));
            $strip_front = max(0, min(30, intval($data['strip_front'] ?? 0)));
            $strip_back = max(0, min(30, intval($data['strip_back'] ?? 0)));
            $is_internal = PBXHelper::boolFlag($data, 'is_internal', 0);
            // Outbound route group: which user group may use this route.
            // 1 is the default; an invalid value falls back to 1 so the route
            // does not land in an unreachable group and silently vanish.
            $route_group = max(1, min(99, intval($data['route_group'] ?? 1)));
            $is_active = PBXHelper::boolFlag($data, 'is_active', 1);
            $is_emergency = PBXHelper::boolFlag($data, 'is_emergency', 0);
            $geolocation_uri = trim((string)($data['geolocation_uri'] ?? ''));
            if ($geolocation_uri !== '') {
                $geolocation_uri = cleanGeolocationUri($geolocation_uri);
                if ($geolocation_uri === null) {
                    throw new \Exception(t('srv_route.err_geolocation_uri'));
                }
            }
            $geolocation_routing = trim((string)($data['geolocation_routing'] ?? 'yes'));
            if (!in_array($geolocation_routing, ['yes', 'no'], true)) {
                $geolocation_routing = 'yes';
            }

            $pin_required = PBXHelper::boolFlag($data, 'pin_required', 0);
            if ($pin_required === 1 && $is_emergency === 1) {
                throw new \Exception(t('srv_route.err_pin_emergency'));
            }
            $parsedPins = self::parsePinCodes((string) ($data['pin_codes'] ?? ''));
            $pin_codes_encrypted = null;
            if (!empty($parsedPins)) {
                $pin_codes_encrypted = SecretBox::encrypt((string) json_encode($parsedPins));
            } elseif ($pin_required === 1) {
                if ($route_id > 0) {
                    $existingEnc = (string) (DBHelper::fetchColumn(
                        "SELECT pin_codes_encrypted FROM pbx_outbound_routes WHERE id = ?",
                        [$route_id]
                    ) ?? '');
                    if ($existingEnc !== '' && !empty(self::decryptPinCodes($existingEnc))) {
                        $pin_codes_encrypted = $existingEnc;
                    }
                }
                if ($pin_codes_encrypted === null) {
                    throw new \Exception(t('srv_route.err_pin_required'));
                }
            }

            $db = getDB();
            $db->beginTransaction();
            try {
                // Trunks: no primary/backup split — a list added one by one and tried in
                // order. Every row can have its own caller ID masking value.
                // trunk_name is limited to names that really exist in pbx_trunks — both
                // for functional correctness and as a defence against dialplan injection.
                $valid_trunk_names = array_column(getDB()->query('SELECT trunk_name FROM pbx_trunks' . ($is_active ? ' WHERE is_active = 1' : '') . ' ORDER BY id LOCK IN SHARE MODE')->fetchAll(PDO::FETCH_ASSOC), 'trunk_name');
                $trunk_names = (array)($data['trunk_name'] ?? []);
                $trunk_cids = (array)($data['trunk_cid'] ?? []);
                $trunks = [];
                foreach ($trunk_names as $i => $tn) {
                    $tn = trim($tn);
                    if ($tn === '') continue;
                    if (!in_array($tn, $valid_trunk_names, true)) {
                        throw new RuntimeException(sprintf(t('srv_route.err_trunk_unavailable'), $tn));
                    }
                    $trunks[] = ['trunk_name' => $tn, 'callerid_override' => cleanRoutePrefix((string) ($trunk_cids[$i] ?? ''))];
                }

                if (empty($route_name) || empty($match_pattern)) {
                    throw new \Exception(t('srv_route.err_out'));
                }
                if (empty($trunks)) {
                    throw new \Exception(t('srv_route.err_trunk'));
                }
                // Asterisk keeps only the first of two identical patterns in a context.
                $dup = DBHelper::fetchOne(
                    "SELECT route_name FROM pbx_outbound_routes WHERE match_pattern = ? AND route_group = ? AND id <> ?",
                    [$match_pattern, $route_group, $route_id]
                );
                if ($dup) {
                    throw new \Exception(sprintf(t('srv_route.err_dup'), $match_pattern, $dup['route_name']));
                }

                $is_new = ($route_id <= 0);
                $saved_id = DBHelper::save('pbx_outbound_routes', [
                    'id' => $route_id,
                    'route_name' => $route_name,
                    'match_pattern' => $match_pattern,
                    'prepend' => $prepend,
                    'append' => $append,
                    'strip_front' => $strip_front,
                    'strip_back' => $strip_back,
                    'trunks_json' => json_encode($trunks),
                    'is_internal' => $is_internal,
                    'is_emergency' => $is_emergency,
                    'pin_required' => $pin_required,
                    'pin_codes_encrypted' => $pin_codes_encrypted,
                    'geolocation_uri' => $geolocation_uri !== '' ? $geolocation_uri : null,
                    'geolocation_routing' => $geolocation_routing,
                    'route_group' => $route_group,
                    'is_active' => $is_active
                ]);
                if ($is_new) {
                    getDB()->prepare("UPDATE pbx_outbound_routes SET sort_order = (SELECT m FROM (SELECT COALESCE(MAX(sort_order), 0) + 1 AS m FROM pbx_outbound_routes) x) WHERE id = ?")->execute([$saved_id]);
                }

                markPendingSync('outbound_dialplan', 'outbound_route', $route_name, "Outbound route: {$route_name}", $is_new ? 'create' : 'update', $_SESSION['user_id'] ?? null);
                markPendingSync('ivrs', 'outbound_route', $route_name, "Outbound route: {$route_name}", $is_new ? 'create' : 'update', $_SESSION['user_id'] ?? null);
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
            return sprintf(t('srv_route.out_saved'), $route_name);
        });
    }

    public static function deleteOutboundRoute($route_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function() use ($route_id) {
            $route_id = intval($route_id);
            $sid = (string)$route_id;
            $refs = \PBX\Destinations\DestinationRegistry::usageCount('outbound_route', $sid)
                + (int) DBHelper::fetchColumn('SELECT COUNT(*) FROM pbx_web_widgets WHERE outbound_route_id = ?', [$route_id]);
            if ($refs > 0) {
                throw new \Exception(t('srv_tc.err_in_use'));
            }
            $route_name = DBHelper::fetchColumn("SELECT route_name FROM pbx_outbound_routes WHERE id = ?", [$route_id]);
            DBHelper::delete('pbx_outbound_routes', 'id', $route_id);
            markPendingSync('outbound_dialplan', 'outbound_route', $route_name ?: ('id_' . $route_id), "Outbound route: " . ($route_name ?: $route_id) . " (deleted)", 'delete', $_SESSION['user_id'] ?? null);
            markPendingSync('ivrs', 'outbound_route', $route_name ?: ('id_' . $route_id), "Outbound route: " . ($route_name ?: $route_id) . " (deleted)", 'delete', $_SESSION['user_id'] ?? null);
            return t('srv_route.out_deleted');
        });
    }

    /**
     * Validates and deduplicates newline/comma-separated 4-12 digit numeric PIN codes.
     *
     * @return list<string>
     */
    public static function parsePinCodes(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }
        $tokens = preg_split('/[\r\n,]+/', $trimmed) ?: [];
        $out = [];
        foreach ($tokens as $tok) {
            $pin = trim($tok);
            if ($pin === '') {
                continue;
            }
            if (!preg_match('/^\d{4,12}$/', $pin)) {
                throw new \Exception(t('srv_route.err_pin_format'));
            }
            $out[$pin] = $pin;
        }
        return array_values($out);
    }

    /**
     * Decrypts stored outbound route PIN codes into a clean list of numeric PIN strings.
     *
     * @return list<string>
     */
    public static function decryptPinCodes(?string $encrypted): array
    {
        $encrypted = trim((string) $encrypted);
        if ($encrypted === '') {
            return [];
        }
        $plain = SecretBox::decrypt($encrypted);
        if ($plain === '') {
            return [];
        }
        $decoded = json_decode($plain, true);
        if (is_array($decoded)) {
            $out = [];
            foreach ($decoded as $p) {
                $pin = trim((string) $p);
                if (preg_match('/^\d{4,12}$/', $pin)) {
                    $out[$pin] = $pin;
                }
            }
            return array_values($out);
        }
        return self::parsePinCodes($plain);
    }
}
