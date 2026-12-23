<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds explicit custom-label flags and immutable pause reason keys so built-in
 * feature code titles and break reason names localize via portal i18n without
 * overwriting administrator-defined labels (issue #262).
 */
final class AddI18nKeysForFeatureCodesAndPauseReasons extends AbstractMigration
{
    /** @var array<string, string> */
    private const BUILTIN_FEATURE_TITLES = [
        'dnd_toggle'        => 'Do Not Disturb (DND) on/off',
        'cf_set'            => 'Set call forwarding',
        'cf_cancel'         => 'Cancel call forwarding',
        'pickup_group'      => 'Group call pickup',
        'pickup_directed'   => 'Directed call pickup',
        'spy'               => 'Call listening (spy)',
        'spy_whisper'       => 'Call whisper',
        'spy_barge'         => 'Call barge',
        'voicemail_my'      => 'My voicemail',
        'voicemail_general' => 'Voicemail login',
        'queue_login'       => 'Queue login (with queue ID, *81<id>)',
        'queue_logout'      => 'Queue logout (with queue ID, *80<id>)',
        'queue_pause'       => 'Queue break (with break ID, *22<id>)',
        'queue_unpause'     => 'End queue break (*23)',
        'conference_join'   => 'Conference room login (*9 / #9)',
        'intercom'          => 'Intercom / Auto-Answer',
        'wakeup'            => 'Wake-up Call',
        'day_night_toggle'  => 'Day / Night Toggle',
    ];

    /** @var array<string, array{code: string, name: string}> */
    private const BUILTIN_PAUSE_REASONS = [
        'break'    => ['code' => '1', 'name' => 'Break'],
        'lunch'    => ['code' => '2', 'name' => 'Lunch'],
        'meeting'  => ['code' => '3', 'name' => 'Meeting'],
        'training' => ['code' => '4', 'name' => 'Training'],
    ];

    public function up(): void
    {
        if ($this->hasTable('pbx_feature_codes')) {
            $table = $this->table('pbx_feature_codes');
            if (!$table->hasColumn('title_is_custom')) {
                $table->addColumn('title_is_custom', 'boolean', [
                    'null' => false,
                    'default' => false,
                    'after' => 'title',
                ])->update();
            }

            // Conservative backfill: only exact unmodified built-in English titles stay title_is_custom = 0.
            $rows = $this->fetchAll('SELECT id, feature_key, title FROM pbx_feature_codes ORDER BY id ASC');
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $key = (string) ($row['feature_key'] ?? '');
                $title = (string) ($row['title'] ?? '');
                $isUnmodifiedDefault = isset(self::BUILTIN_FEATURE_TITLES[$key])
                    && $title === self::BUILTIN_FEATURE_TITLES[$key];
                $flag = $isUnmodifiedDefault ? 0 : 1;
                $this->execute("UPDATE pbx_feature_codes SET title_is_custom = {$flag} WHERE id = {$id}");
            }
        }

        if ($this->hasTable('cc_pause_reasons')) {
            $table = $this->table('cc_pause_reasons');
            $changed = false;
            if (!$table->hasColumn('reason_key')) {
                $table->addColumn('reason_key', 'string', [
                    'limit' => 50,
                    'null' => true,
                    'default' => null,
                    'after' => 'code',
                ]);
                $changed = true;
            }
            if (!$table->hasColumn('name_is_custom')) {
                $table->addColumn('name_is_custom', 'boolean', [
                    'null' => false,
                    'default' => false,
                    'after' => 'name',
                ]);
                $changed = true;
            }
            if ($changed) {
                $table->update();
            }
            if (!$table->hasIndexByName('uniq_cc_pause_reasons_key')) {
                $table->addIndex(['reason_key'], ['unique' => true, 'name' => 'uniq_cc_pause_reasons_key'])->update();
            }

            // Conservative backfill: default every existing row to custom, then attach
            // immutable reason_key + name_is_custom = 0 only for exact unmodified defaults.
            $rows = $this->fetchAll('SELECT id, code, name, reason_key FROM cc_pause_reasons ORDER BY id ASC');
            $usedKeys = [];
            foreach ($rows as $row) {
                $existingKey = trim((string) ($row['reason_key'] ?? ''));
                if ($existingKey !== '') {
                    $usedKeys[$existingKey] = true;
                }
            }

            $matchedIds = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if (trim((string) ($row['reason_key'] ?? '')) !== '') {
                    continue;
                }
                $this->execute("UPDATE cc_pause_reasons SET name_is_custom = 1 WHERE id = {$id}");
            }

            // Pass 1: exact seeded code + exact unmodified English default name.
            foreach (self::BUILTIN_PAUSE_REASONS as $rKey => $def) {
                if (isset($usedKeys[$rKey])) {
                    continue;
                }
                foreach ($rows as $row) {
                    $id = (int) $row['id'];
                    if (isset($matchedIds[$id]) || trim((string) ($row['reason_key'] ?? '')) !== '') {
                        continue;
                    }
                    if ((string) ($row['code'] ?? '') === $def['code'] && (string) ($row['name'] ?? '') === $def['name']) {
                        $quotedKey = "'" . addslashes($rKey) . "'";
                        $this->execute("UPDATE cc_pause_reasons SET reason_key = {$quotedKey}, name_is_custom = 0 WHERE id = {$id}");
                        $usedKeys[$rKey] = true;
                        $matchedIds[$id] = true;
                        break;
                    }
                }
            }

            // Pass 2: exact unmodified English default name even if admin changed dial code.
            foreach (self::BUILTIN_PAUSE_REASONS as $rKey => $def) {
                if (isset($usedKeys[$rKey])) {
                    continue;
                }
                foreach ($rows as $row) {
                    $id = (int) $row['id'];
                    if (isset($matchedIds[$id]) || trim((string) ($row['reason_key'] ?? '')) !== '') {
                        continue;
                    }
                    if ((string) ($row['name'] ?? '') === $def['name']) {
                        $quotedKey = "'" . addslashes($rKey) . "'";
                        $this->execute("UPDATE cc_pause_reasons SET reason_key = {$quotedKey}, name_is_custom = 0 WHERE id = {$id}");
                        $usedKeys[$rKey] = true;
                        $matchedIds[$id] = true;
                        break;
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if ($this->hasTable('cc_pause_reasons')) {
            $table = $this->table('cc_pause_reasons');
            if ($table->hasIndexByName('uniq_cc_pause_reasons_key')) {
                $table->removeIndexByName('uniq_cc_pause_reasons_key')->update();
            }
            $changed = false;
            if ($table->hasColumn('reason_key')) {
                $table->removeColumn('reason_key');
                $changed = true;
            }
            if ($table->hasColumn('name_is_custom')) {
                $table->removeColumn('name_is_custom');
                $changed = true;
            }
            if ($changed) {
                $table->update();
            }
        }

        if ($this->hasTable('pbx_feature_codes')) {
            $table = $this->table('pbx_feature_codes');
            if ($table->hasColumn('title_is_custom')) {
                $table->removeColumn('title_is_custom')->update();
            }
        }
    }
}
