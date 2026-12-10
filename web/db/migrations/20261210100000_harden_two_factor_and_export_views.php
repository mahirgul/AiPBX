<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Security hardening migration:
 *  - Widens sys_users.two_factor_secret to VARCHAR(255) for SecretBox ('sb1:...')
 *    encrypted TOTP seeds and adds two_factor_last_step for atomic TOTP
 *    single-use replay prevention.
 *  - Redefines v_export_cdrs_pii without recording_path so scheduled task
 *    export views never expose internal filesystem recording paths.
 */
final class HardenTwoFactorAndExportViews extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('sys_users')) {
            $table = $this->table('sys_users');
            if ($table->hasColumn('two_factor_secret')) {
                $table->changeColumn('two_factor_secret', 'string', [
                    'limit' => 255,
                    'null' => true,
                    'default' => null,
                ]);
            }
            if (!$table->hasColumn('two_factor_last_step')) {
                $table->addColumn('two_factor_last_step', 'biginteger', [
                    'signed' => true,
                    'null' => true,
                    'default' => null,
                    'after' => 'two_factor_confirmed_at',
                ]);
            }
            $table->save();
        }

        if ($this->hasTable('cdrs')) {
            $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_cdrs_pii` AS
                SELECT
                    `id`,
                    `call_id`,
                    `linkedid`,
                    `caller_num`,
                    `queue_name`,
                    `agent_extension`,
                    `agent_name`,
                    `start_time`,
                    `answer_time`,
                    `end_time`,
                    `duration`,
                    `billsec`,
                    `ring_sec`,
                    `status`,
                    `did`,
                    `device_type`,
                    `created_at`
                FROM `cdrs`");
        }
    }

    public function down(): void
    {
        if ($this->hasTable('sys_users')) {
            $table = $this->table('sys_users');
            if ($table->hasColumn('two_factor_last_step')) {
                $table->removeColumn('two_factor_last_step')->save();
            }
        }
    }
}
