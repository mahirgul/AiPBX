<?php
/**
 * Internal destination numbers — central registry and conflict validation.
 *
 * This file knows "which entities can carry a number" and "is this number
 * free". It does NOT know about dialplan generation — that lives in
 * src/sync/SyncInternalNumbers.php. The split exists so the generator side
 * can be reduced to a testable pure function (buildInternalNumbersConf).
 *
 * TO GIVE A NEW ENTITY TYPE A NUMBER: add one row to INTERNAL_NUMBER_SOURCES.
 * Validation, generation, the panel list and the smoke-test rule all read
 * from there.
 */

require_once __DIR__ . '/../config.php';

/**
 * dest_type / dest_col: the values used in the
 * buildDestinationLines($dest_type, $dest_id) call.
 *
 * CAUTION — dest_col of the 'hangup' row: the 'hangup' branch of
 * buildDestinationLines() looks dest_id up as `pbx_hangup_actions.action_key`
 * ("WHERE ha.action_key = ?"), NOT as a numeric id. With 'id' here the query
 * finds no row and every call silently becomes a plain Hangup() — the chosen
 * "busy tone"/"network busy" behaviour and its announcement are lost.
 */
const INTERNAL_NUMBER_SOURCES = [
    'ivr' => [
        'table' => 'pbx_ivrs', 'label_col' => 'title',
        'dest_type' => 'ivr', 'dest_col' => 'id',
        'ui' => 'IVR menu',
    ],
    'queue' => [
        'table' => 'pbx_queues', 'label_col' => 'title',
        'dest_type' => 'queue', 'dest_col' => 'id',
        'ui' => 'Queue',
    ],
    'time_condition' => [
        'table' => 'pbx_time_conditions', 'label_col' => 'title',
        'dest_type' => 'time_condition', 'dest_col' => 'id',
        'ui' => 'Time condition',
    ],
    'announcement' => [
        'table' => 'pbx_announcements', 'label_col' => 'title',
        'dest_type' => 'announcement', 'dest_col' => 'id',
        'ui' => 'Announcement',
    ],
    'ring_group' => [
        'table' => 'pbx_ring_groups', 'label_col' => 'name',
        'dest_type' => 'ring_group', 'dest_col' => 'id',
        'ui' => 'Ring group',
    ],
    'conference' => [
        'table' => 'pbx_conferences', 'label_col' => 'title',
        'dest_type' => 'conference', 'dest_col' => 'id',
        'ui' => 'Conference room',
    ],
    'ai_app' => [
        'table' => 'pbx_ai_apps', 'label_col' => 'title',
        'dest_type' => 'ai_app', 'dest_col' => 'id',
        'ui' => 'AI application',
    ],
    'hangup' => [
        'table' => 'pbx_hangup_actions', 'label_col' => 'title',
        'dest_type' => 'hangup', 'dest_col' => 'action_key',
        'ui' => 'Hangup action',
    ],
    'paging' => [
        'table' => 'pbx_paging_groups', 'label_col' => 'name',
        'dest_type' => 'paging', 'dest_col' => 'id',
        'ui' => 'Paging group',
    ],
    'voicemail_blast' => [
        'table' => 'pbx_voicemail_blast_groups', 'label_col' => 'name',
        'dest_type' => 'voicemail_blast', 'dest_col' => 'id',
        'ui' => 'Voicemail blast group',
    ],
];

/** Keeps only the digits of a user input. */
function internalNumberSanitize($raw): string
{
    return preg_replace('/[^0-9]/', '', trim((string) $raw));
}

/**
 * Plugin destination modules that expose optional internal dial numbers.
 *
 * @return list<\PBX\Destinations\PBXPluginDestinationInterface>
 */
function pluginInternalNumberModules(): array
{
    try {
        if (!class_exists('\PBX\Destinations\DestinationRegistry', false)) {
            $regFile = dirname(__DIR__) . '/modules/destinations/DestinationRegistry.php';
            if (is_file($regFile)) {
                require_once $regFile;
            }
        }
        if (!class_exists('\PBX\Destinations\DestinationRegistry', false)) {
            return [];
        }
        $mods = [];
        foreach (\PBX\Destinations\DestinationRegistry::getPluginModules() as $mod) {
            if ($mod->getInternalNumberSourceKey() !== '') {
                $mods[] = $mod;
            }
        }
        return $mods;
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * Returns ALL active entities with a number in one list.
 * Sorted by number — so the diff of the generated conf file stays stable.
 */
function internalNumberEntries(): array
{
    $db = getDB();
    $out = [];

    foreach (INTERNAL_NUMBER_SOURCES as $key => $src) {
        $sql = "SELECT id, internal_number, {$src['label_col']} AS label, {$src['dest_col']} AS dest_id
                FROM {$src['table']}
                WHERE is_active = 1 AND internal_number IS NOT NULL AND internal_number <> ''";
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $num = internalNumberSanitize($row['internal_number']);
            if ($num === '') continue;
            $out[] = [
                'number'    => $num,
                'source'    => $key,
                'dest_type' => $src['dest_type'],
                'dest_id'   => (string) $row['dest_id'],
                'label'     => (string) $row['label'],
                'row_id'    => (int) $row['id'],
            ];
        }
    }

    foreach (pluginInternalNumberModules() as $mod) {
        $srcKey = $mod->getInternalNumberSourceKey();
        $destType = $mod->getKey();
        try {
            foreach ($mod->getInternalNumbers() as $row) {
                $num = internalNumberSanitize($row['number']);
                if ($num === '') continue;
                $out[] = [
                    'number'    => $num,
                    'source'    => $srcKey,
                    'dest_type' => $destType,
                    'dest_id'   => $row['dest_id'],
                    'label'     => $row['label'],
                    'row_id'    => $row['id'],
                ];
            }
        } catch (\Throwable $e) {
            error_log("plugin internal numbers ({$srcKey}): " . $e->getMessage());
        }
    }

    usort($out, fn($a, $b) => strcmp($a['number'], $b['number']));
    return $out;
}

/**
 * When the number is used by someone, returns "who" in human-readable form;
 * null when it is free.
 *
 * $skipSource/$skipId: so the record's OWN number does not count as a
 * conflict (saving while editing without changing the number must not fail).
 */
function internalNumberOwner(string $number, ?string $skipSource = null, int $skipId = 0): ?string
{
    $number = internalNumberSanitize($number);
    if ($number === '') return null;
    $db = getDB();

    // While a user is being edited, their own extension is not a conflict ($skipSource = 'user' or 'sys_users').
    if (($skipSource === 'user' || $skipSource === 'sys_users') && $skipId > 0) {
        $u = $db->prepare("SELECT full_name, extension_type FROM sys_users WHERE extension = ? AND id != ? LIMIT 1");
        $u->execute([$number, $skipId]);
    } else {
        $u = $db->prepare("SELECT full_name, extension_type FROM sys_users WHERE extension = ? LIMIT 1");
        $u->execute([$number]);
    }
    if ($row = $u->fetch(PDO::FETCH_ASSOC)) {
        $type = ($row['extension_type'] === 'fax') ? t('internal_number.fax_extension') : t('internal_number.extension');
        return "{$type}: " . $row['full_name'];
    }

    $f = $db->prepare("SELECT feature_key, title, title_is_custom FROM pbx_feature_codes WHERE code = ? LIMIT 1");
    $f->execute([$number]);
    if ($fcRow = $f->fetch(PDO::FETCH_ASSOC)) {
        $fcLabel = class_exists('FeatureCodeRepository')
            ? FeatureCodeRepository::displayTitle($fcRow)
            : (string) ($fcRow['title'] ?? '');
        if ($fcLabel !== '') {
            return sprintf(t('internal_number.feature_code'), $fcLabel);
        }
    }

    // A trunk with an all-digit name shares the `sip` rows of the extension with that number.
    $tr = $db->prepare("SELECT trunk_name FROM pbx_trunks WHERE trunk_name = ? LIMIT 1");
    $tr->execute([$number]);
    if ($name = $tr->fetchColumn()) {
        return sprintf(t('internal_number.trunk'), $name);
    }

    foreach (INTERNAL_NUMBER_SOURCES as $key => $src) {
        $sql = "SELECT {$src['label_col']} AS label FROM {$src['table']} WHERE internal_number = ?";
        $params = [$number];
        if ($key === $skipSource && $skipId > 0) {
            $sql .= " AND id <> ?";
            $params[] = $skipId;
        }
        $st = $db->prepare($sql . " LIMIT 1");
        $st->execute($params);
        if ($label = $st->fetchColumn()) {
            return t('internal_number.src_' . $key, $src['ui']) . ": " . $label;
        }
    }

    foreach (pluginInternalNumberModules() as $mod) {
        $srcKey = $mod->getInternalNumberSourceKey();
        $uiLabel = $mod->getInternalNumberUiLabel();
        try {
            foreach ($mod->getAllInternalNumbers() as $row) {
                $rowNum = internalNumberSanitize($row['number']);
                if ($rowNum === '' || $rowNum !== $number) {
                    continue;
                }
                if ($srcKey === $skipSource && $skipId > 0 && $row['id'] === $skipId) {
                    continue;
                }
                $label = trim($row['label']) ?: $rowNum;
                return $uiLabel . ': ' . $label;
            }
        } catch (\Throwable $e) {
            // Fault-isolated per plugin.
        }
    }

    // Login-less fax DIDs in sys_did_mappings are also dialable internal/fax numbers.
    if ($skipSource !== 'did' && $skipSource !== 'fax_did') {
        try {
            $didSql = "SELECT department_name, did_extension FROM sys_did_mappings WHERE did_extension = ? AND is_active = 1";
            $didParams = [$number];
            if (($skipSource === 'user' || $skipSource === 'sys_users') && $skipId > 0) {
                $didSql .= " AND (assigned_user_id IS NULL OR assigned_user_id <> ?)";
                $didParams[] = $skipId;
            }
            $did = $db->prepare($didSql . " LIMIT 1");
            $did->execute($didParams);
            if ($didRow = $did->fetch(PDO::FETCH_ASSOC)) {
                $label = trim((string) ($didRow['department_name'] ?? '')) ?: (string) $didRow['did_extension'];
                return t('internal_number.fax_extension') . ': ' . $label;
            }
        } catch (\Throwable $e) {
            // Pre-migration safety.
        }
    }

    // Time condition override codes can also be numeric dial codes.
    try {
        $tcSql = "SELECT title FROM pbx_time_conditions WHERE override_code = ?";
        $tcParams = [$number];
        if ($skipSource === 'time_condition' && $skipId > 0) {
            $tcSql .= " AND id <> ?";
            $tcParams[] = $skipId;
        }
        $tc = $db->prepare($tcSql . " LIMIT 1");
        $tc->execute($tcParams);
        if ($tcLabel = $tc->fetchColumn()) {
            return t('internal_number.src_time_condition', 'Time condition') . ': ' . (string) $tcLabel;
        }
    } catch (\Throwable $e) {
        // Pre-migration safety.
    }

    if ($skipSource !== 'parking') {
        try {
            $pk = $db->query("SELECT parkext, slot_start, slot_end FROM pbx_parking WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($pk) {
                $parkext = internalNumberSanitize((string) $pk['parkext']);
                $sStart = (int) $pk['slot_start'];
                $sEnd = (int) $pk['slot_end'];
                $numInt = ctype_digit($number) ? (int) $number : -1;
                $numLen = strlen($number);
                if ($number === $parkext || ($numInt >= $sStart && $numInt <= $sEnd && $numLen >= strlen((string) $sStart) && $numLen <= strlen((string) $sEnd))) {
                    return sprintf(t('internal_number.parking', 'Call parking (%s / %d–%d)'), $parkext, $sStart, $sEnd);
                }
            }
        } catch (\Throwable $e) {
            // Pre-migration safety.
        }
    }

    return null;
}

/**
 * Batch version of internalNumberOwner(): checks a list of candidate numbers in
 * O(tables) queries instead of O(numbers * tables).
 *
 * @param list<string> $numbers
 * @return array<string, string> conflicting number => human-readable owner
 */
function internalNumberOwners(array $numbers, ?string $skipSource = null, int $skipId = 0): array
{
    $clean = [];
    foreach ($numbers as $raw) {
        $n = internalNumberSanitize($raw);
        if ($n !== '') {
            $clean[$n] = true;
        }
    }
    if ($clean === []) {
        return [];
    }
    $list = array_keys($clean);
    $in = implode(',', array_fill(0, count($list), '?'));
    $db = getDB();
    $owners = [];

    // 1. sys_users
    $uSql = "SELECT extension, full_name, extension_type FROM sys_users WHERE extension IN ({$in})";
    $uParams = $list;
    if (($skipSource === 'user' || $skipSource === 'sys_users') && $skipId > 0) {
        $uSql .= ' AND id != ?';
        $uParams[] = $skipId;
    }
    $u = $db->prepare($uSql);
    $u->execute($uParams);
    foreach ($u->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ext = (string) $row['extension'];
        if (!isset($owners[$ext])) {
            $type = ($row['extension_type'] === 'fax') ? t('internal_number.fax_extension') : t('internal_number.extension');
            $owners[$ext] = "{$type}: " . $row['full_name'];
        }
    }

    // 2. pbx_feature_codes
    $f = $db->prepare("SELECT code, feature_key, title, title_is_custom FROM pbx_feature_codes WHERE code IN ({$in})");
    $f->execute($list);
    foreach ($f->fetchAll(PDO::FETCH_ASSOC) as $fcRow) {
        $code = (string) $fcRow['code'];
        if (!isset($owners[$code])) {
            $fcLabel = class_exists('FeatureCodeRepository')
                ? FeatureCodeRepository::displayTitle($fcRow)
                : (string) ($fcRow['title'] ?? '');
            if ($fcLabel !== '') {
                $owners[$code] = sprintf(t('internal_number.feature_code'), $fcLabel);
            }
        }
    }

    // 3. pbx_trunks
    $tr = $db->prepare("SELECT trunk_name FROM pbx_trunks WHERE trunk_name IN ({$in})");
    $tr->execute($list);
    foreach ($tr->fetchAll(PDO::FETCH_COLUMN) as $name) {
        $nameStr = (string) $name;
        if (!isset($owners[$nameStr])) {
            $owners[$nameStr] = sprintf(t('internal_number.trunk'), $nameStr);
        }
    }

    // 4. INTERNAL_NUMBER_SOURCES
    foreach (INTERNAL_NUMBER_SOURCES as $key => $src) {
        $sql = "SELECT internal_number, {$src['label_col']} AS label FROM {$src['table']} WHERE internal_number IN ({$in})";
        $params = $list;
        if ($key === $skipSource && $skipId > 0) {
            $sql .= ' AND id <> ?';
            $params[] = $skipId;
        }
        $st = $db->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $num = (string) $row['internal_number'];
            if (!isset($owners[$num]) && $row['label'] !== null && $row['label'] !== '') {
                $owners[$num] = t('internal_number.src_' . $key, $src['ui']) . ': ' . $row['label'];
            }
        }
    }

    // 4b. Plugin destination internal numbers
    foreach (pluginInternalNumberModules() as $mod) {
        $srcKey = $mod->getInternalNumberSourceKey();
        $uiLabel = $mod->getInternalNumberUiLabel();
        try {
            foreach ($mod->getAllInternalNumbers() as $row) {
                $num = internalNumberSanitize($row['number']);
                if ($num === '' || !isset($clean[$num]) || isset($owners[$num])) {
                    continue;
                }
                if ($srcKey === $skipSource && $skipId > 0 && $row['id'] === $skipId) {
                    continue;
                }
                $label = trim($row['label']) ?: $num;
                $owners[$num] = $uiLabel . ': ' . $label;
            }
        } catch (\Throwable $e) {
            // Fault-isolated per plugin.
        }
    }

    // 5. sys_did_mappings
    if ($skipSource !== 'did' && $skipSource !== 'fax_did') {
        try {
            $didSql = "SELECT did_extension, department_name FROM sys_did_mappings WHERE did_extension IN ({$in}) AND is_active = 1";
            $didParams = $list;
            if (($skipSource === 'user' || $skipSource === 'sys_users') && $skipId > 0) {
                $didSql .= ' AND (assigned_user_id IS NULL OR assigned_user_id <> ?)';
                $didParams[] = $skipId;
            }
            $did = $db->prepare($didSql);
            $did->execute($didParams);
            foreach ($did->fetchAll(PDO::FETCH_ASSOC) as $didRow) {
                $num = (string) $didRow['did_extension'];
                if (!isset($owners[$num])) {
                    $label = trim((string) ($didRow['department_name'] ?? '')) ?: $num;
                    $owners[$num] = t('internal_number.fax_extension') . ': ' . $label;
                }
            }
        } catch (\Throwable $e) {
            // Pre-migration safety.
        }
    }

    // 6. pbx_time_conditions override_code
    try {
        $tcSql = "SELECT override_code, title FROM pbx_time_conditions WHERE override_code IN ({$in})";
        $tcParams = $list;
        if ($skipSource === 'time_condition' && $skipId > 0) {
            $tcSql .= ' AND id <> ?';
            $tcParams[] = $skipId;
        }
        $tc = $db->prepare($tcSql);
        $tc->execute($tcParams);
        foreach ($tc->fetchAll(PDO::FETCH_ASSOC) as $tcRow) {
            $num = (string) $tcRow['override_code'];
            if (!isset($owners[$num]) && $tcRow['title'] !== null && $tcRow['title'] !== '') {
                $owners[$num] = t('internal_number.src_time_condition', 'Time condition') . ': ' . (string) $tcRow['title'];
            }
        }
    } catch (\Throwable $e) {
        // Pre-migration safety.
    }

    // 7. pbx_parking
    if ($skipSource !== 'parking') {
        try {
            $pk = $db->query("SELECT parkext, slot_start, slot_end FROM pbx_parking WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($pk) {
                $parkext = internalNumberSanitize((string) $pk['parkext']);
                $sStart = (int) $pk['slot_start'];
                $sEnd = (int) $pk['slot_end'];
                $minLen = strlen((string) $sStart);
                $maxLen = strlen((string) $sEnd);
                foreach ($list as $num) {
                    if (isset($owners[$num])) {
                        continue;
                    }
                    $numInt = ctype_digit($num) ? (int) $num : -1;
                    $numLen = strlen($num);
                    if ($num === $parkext || ($numInt >= $sStart && $numInt <= $sEnd && $numLen >= $minLen && $numLen <= $maxLen)) {
                        $owners[$num] = sprintf(t('internal_number.parking', 'Call parking (%s / %d–%d)'), $parkext, $sStart, $sEnd);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Pre-migration safety.
        }
    }

    return $owners;
}

/**
 * The number offered for a new extension: one above the highest extension,
 * skipping numbers anything else uses. '' when there is no extension yet or no room.
 */
function nextFreeExtension(): string
{
    $max = (string) getDB()->query("SELECT extension FROM sys_users WHERE extension REGEXP '^[0-9]{3,6}$'
                                    ORDER BY CAST(extension AS UNSIGNED) DESC LIMIT 1")->fetchColumn();
    if ($max === '') {
        return '';
    }
    for ($n = (int) $max + 1, $end = $n + 200; $n < $end && $n <= 999999; $n++) {
        if (internalNumberOwner((string) $n) === null) {
            return (string) $n;
        }
    }
    return '';
}

/**
 * Throws \Exception when the number cannot be saved. An empty number is
 * allowed (the field is optional) and passes silently.
 *
 * Length limits: at least 2, because a single-digit number gets mixed up with
 * IVR key matches and emergency shortcuts; at most 6, because the column is
 * VARCHAR(10) and 7+ digits enter outside-number territory.
 */
function assertInternalNumberAvailable(string $number, string $sourceKey, int $ownerId): void
{
    $number = internalNumberSanitize($number);
    if ($number === '') return;

    $len = strlen($number);
    if ($len < 2 || $len > 6) {
        throw new \Exception(sprintf(t('internal_number.err_length'), $number));
    }

    $owner = internalNumberOwner($number, $sourceKey, $ownerId);
    if ($owner !== null) {
        throw new \Exception(sprintf(t('internal_number.err_used_choose'), $number, $owner));
    }
}

/**
 * Converts an Asterisk number pattern ("_[4-9]XXX") to PCRE.
 *
 * Only the subset really used in outbound route patterns is supported:
 * X Z N dot bang, bracket ranges and plain digits. On an unsupported
 * character it returns null and the caller SKIPS that pattern — a false
 * alarm is worse than staying silent.
 */
function asteriskPatternToRegex(string $pattern): ?string
{
    $p = trim($pattern);
    if ($p === '') return null;

    if ($p[0] !== '_') {
        return '/^' . preg_quote($p, '/') . '$/';
    }

    $p = substr($p, 1);
    $re = '';
    $len = strlen($p);
    for ($i = 0; $i < $len; $i++) {
        $c = $p[$i];
        if ($c === 'X')            { $re .= '[0-9]'; }
        elseif ($c === 'Z')        { $re .= '[1-9]'; }
        elseif ($c === 'N')        { $re .= '[2-9]'; }
        elseif ($c === '.')        { $re .= '.+'; }
        elseif ($c === '!')        { $re .= '.*'; }
        elseif ($c === '-')        { /* Asterisk ignores dashes in patterns */ }
        elseif (ctype_digit($c))   { $re .= $c; }
        elseif ($c === '[') {
            $end = strpos($p, ']', $i);
            if ($end === false) return null;
            $ic = substr($p, $i + 1, $end - $i - 1);
            if (!preg_match('/^[0-9\-]+$/', $ic)) return null;
            $re .= '[' . $ic . ']';
            $i = $end;
        }
        else { return null; }
    }

    return '/^' . $re . '$/';
}

/**
 * Returns a warning text when the number also matches an active outbound
 * route pattern. It does NOT BLOCK — Asterisk's match order already prefers
 * the internal destination (from-internal-pbx-ortak searches its own include
 * before outbound), but the admin needs to know this number no longer goes
 * out through the PBX.
 */
function internalNumberRouteWarning(string $number): ?string
{
    $number = internalNumberSanitize($number);
    if ($number === '') return null;

    $rows = getDB()->query(
        "SELECT route_name, match_pattern FROM pbx_outbound_routes WHERE is_active = 1"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $re = asteriskPatternToRegex((string) $r['match_pattern']);
        if ($re === null) continue;
        if (preg_match($re, $number) === 1) {
            return sprintf(t('internal_number.warn_outbound'), $number, $r['match_pattern'], $r['route_name']);
        }
    }

    return null;
}

/**
 * Throws a clear error when the number is used by another record (extension,
 * feature code, IVR, queue, conference, ring group…).
 *
 * The conference and ring group services called this function but it had
 * never been defined: saving died with "Call to undefined function".
 *
 * @param string|null $source  the record's own source ('conference', 'ring_group', 'user'…)
 * @param int         $id      id of the edited record (its own number is not a conflict)
 */
function internalNumberValidate(string $number, ?string $source = null, int $id = 0): void
{
    $owner = internalNumberOwner($number, $source, $id);
    if ($owner !== null) {
        throw new \Exception(sprintf(t('internal_number.err_used'), $number, $owner));
    }
}
