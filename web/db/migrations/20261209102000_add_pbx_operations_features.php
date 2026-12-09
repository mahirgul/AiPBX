<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds database tables, columns, and feature codes for:
 * - Paging & Intercom groups (pbx_paging_groups)
 * - Voicemail Blast groups (pbx_voicemail_blast_groups)
 * - Asterisk failed-registration IP ACL blocks (sys_asterisk_acl_blocks)
 * - Day/Night manual override & phone toggle code on pbx_time_conditions
 * - PIN code protection on pbx_outbound_routes
 * - Built-in feature codes for intercom (*54), wake-up call (*88), day/night toggle (*28)
 */
final class AddPbxOperationsFeatures extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_paging_groups')) {
            $this->table('pbx_paging_groups', [
                'engine' => 'InnoDB',
                'encoding' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ])
                ->addColumn('name', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('internal_number', 'string', ['limit' => 20, 'null' => true, 'default' => null])
                ->addColumn('members_json', 'text', ['null' => false])
                ->addColumn('duplex', 'boolean', ['default' => 0, 'null' => false])
                ->addColumn('skip_busy', 'boolean', ['default' => 1, 'null' => false])
                ->addColumn('auto_answer', 'boolean', ['default' => 1, 'null' => false])
                ->addColumn('beep', 'boolean', ['default' => 1, 'null' => false])
                ->addColumn('timeout_sec', 'integer', ['default' => 30, 'null' => false])
                ->addColumn('is_active', 'boolean', ['default' => 1, 'null' => false])
                ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
                ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
                ->addIndex(['internal_number'])
                ->addIndex(['is_active'])
                ->create();
        }

        if (!$this->hasTable('pbx_voicemail_blast_groups')) {
            $this->table('pbx_voicemail_blast_groups', [
                'engine' => 'InnoDB',
                'encoding' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ])
                ->addColumn('name', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('internal_number', 'string', ['limit' => 20, 'null' => true, 'default' => null])
                ->addColumn('members_json', 'text', ['null' => false])
                ->addColumn('announcement_id', 'integer', ['null' => true, 'default' => null])
                ->addColumn('skip_instructions', 'boolean', ['default' => 0, 'null' => false])
                ->addColumn('is_active', 'boolean', ['default' => 1, 'null' => false])
                ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
                ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
                ->addIndex(['internal_number'])
                ->addIndex(['is_active'])
                ->create();
        }

        if (!$this->hasTable('sys_asterisk_acl_blocks')) {
            $this->table('sys_asterisk_acl_blocks', [
                'engine' => 'InnoDB',
                'encoding' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ])
                ->addColumn('ip_cidr', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('reason', 'string', ['limit' => 120, 'null' => false, 'default' => ''])
                ->addColumn('source', 'string', ['limit' => 32, 'null' => false, 'default' => 'auto_failed_reg'])
                ->addColumn('failed_count', 'integer', ['default' => 0, 'null' => false])
                ->addColumn('is_active', 'boolean', ['default' => 1, 'null' => false])
                ->addColumn('expires_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('created_by', 'integer', ['null' => true, 'default' => null])
                ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
                ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
                ->addIndex(['ip_cidr'], ['unique' => true, 'name' => 'uniq_sys_asterisk_acl_ip_cidr'])
                ->addIndex(['is_active', 'expires_at'])
                ->addIndex(['source'])
                ->create();
        }

        if ($this->hasTable('pbx_time_conditions')) {
            $tc = $this->table('pbx_time_conditions');
            $tcDirty = false;
            if (!$tc->hasColumn('override_mode')) {
                $opts = ['limit' => 16, 'null' => false, 'default' => 'auto'];
                if ($tc->hasColumn('timezone')) {
                    $opts['after'] = 'timezone';
                }
                $tc->addColumn('override_mode', 'string', $opts);
                $tcDirty = true;
            }
            if (!$tc->hasColumn('override_code')) {
                $tc->addColumn('override_code', 'string', ['limit' => 20, 'null' => true, 'default' => null, 'after' => 'override_mode']);
                $tcDirty = true;
            }
            if ($tcDirty) {
                $tc->update();
            }
        }

        if ($this->hasTable('pbx_outbound_routes')) {
            $routes = $this->table('pbx_outbound_routes');
            $routesDirty = false;
            if (!$routes->hasColumn('pin_required')) {
                $opts = ['null' => false, 'default' => 0];
                if ($routes->hasColumn('is_emergency')) {
                    $opts['after'] = 'is_emergency';
                }
                $routes->addColumn('pin_required', 'boolean', $opts);
                $routesDirty = true;
            }
            if (!$routes->hasColumn('pin_codes_encrypted')) {
                $routes->addColumn('pin_codes_encrypted', 'text', ['null' => true, 'default' => null, 'after' => 'pin_required']);
                $routesDirty = true;
            }
            if ($routesDirty) {
                $routes->update();
            }
        }

        if ($this->hasTable('pbx_feature_codes')) {
            $codes = [
                [
                    'feature_key' => 'intercom',
                    'title' => 'Intercom / Auto-Answer',
                    'code' => '*54',
                    'allowed_roles' => 'admin,cc_manager,cc_agent,user',
                ],
                [
                    'feature_key' => 'wakeup',
                    'title' => 'Wake-up Call',
                    'code' => '*88',
                    'allowed_roles' => 'admin,cc_manager,cc_agent,user',
                ],
                [
                    'feature_key' => 'day_night_toggle',
                    'title' => 'Day / Night Toggle',
                    'code' => '*28',
                    'allowed_roles' => 'admin,cc_manager',
                ],
            ];

            foreach ($codes as $fc) {
                $keyQuoted = "'" . addslashes($fc['feature_key']) . "'";
                $titleQuoted = "'" . addslashes($fc['title']) . "'";
                $codeQuoted = "'" . addslashes($fc['code']) . "'";
                $rolesQuoted = "'" . addslashes($fc['allowed_roles']) . "'";
                $existing = $this->query(
                    "SELECT id FROM `pbx_feature_codes` WHERE `feature_key` = {$keyQuoted} OR `code` = {$codeQuoted}"
                )->fetchAll();
                if (empty($existing)) {
                    $this->execute(
                        "INSERT IGNORE INTO `pbx_feature_codes` (`feature_key`, `title`, `code`, `allowed_roles`, `is_active`) "
                        . "VALUES ({$keyQuoted}, {$titleQuoted}, {$codeQuoted}, {$rolesQuoted}, 1)"
                    );
                }
            }
        }
    }

    public function down(): void
    {
        if ($this->hasTable('pbx_feature_codes')) {
            $this->execute(
                "DELETE FROM `pbx_feature_codes` WHERE `feature_key` IN ('intercom', 'wakeup', 'day_night_toggle')"
            );
        }

        if ($this->hasTable('pbx_outbound_routes')) {
            $routes = $this->table('pbx_outbound_routes');
            $routesDirty = false;
            if ($routes->hasColumn('pin_codes_encrypted')) {
                $routes->removeColumn('pin_codes_encrypted');
                $routesDirty = true;
            }
            if ($routes->hasColumn('pin_required')) {
                $routes->removeColumn('pin_required');
                $routesDirty = true;
            }
            if ($routesDirty) {
                $routes->update();
            }
        }

        if ($this->hasTable('pbx_time_conditions')) {
            $tc = $this->table('pbx_time_conditions');
            $tcDirty = false;
            if ($tc->hasColumn('override_code')) {
                $tc->removeColumn('override_code');
                $tcDirty = true;
            }
            if ($tc->hasColumn('override_mode')) {
                $tc->removeColumn('override_mode');
                $tcDirty = true;
            }
            if ($tcDirty) {
                $tc->update();
            }
        }

        if ($this->hasTable('sys_asterisk_acl_blocks')) {
            $this->table('sys_asterisk_acl_blocks')->drop()->save();
        }
        if ($this->hasTable('pbx_voicemail_blast_groups')) {
            $this->table('pbx_voicemail_blast_groups')->drop()->save();
        }
        if ($this->hasTable('pbx_paging_groups')) {
            $this->table('pbx_paging_groups')->drop()->save();
        }
    }
}
