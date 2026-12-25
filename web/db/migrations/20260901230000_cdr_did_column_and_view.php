<?php

use Phinx\Migration\AbstractMigration;

/**
 * The dialed number showed as "s" in the report for incoming calls.
 *
 * Why: the inbound route dialplan does `Goto(app-timecondition-1,s,1)` and
 * the CDR's `dst` field keeps that Goto target ("s"). The `cdrs` view joined
 * `pbx_dids` on `dst` too, so the match never worked and it said "Inbound
 * route: s".
 *
 * The dialplan already wrote `Set(CDR(did)=...)`, but the `asteriskcdr` table
 * had NO `did` column — cdr_adaptive_odbc only writes existing columns, so the
 * DID was stored nowhere.
 */
final class CdrDidColumnAndView extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->table('asteriskcdr')->hasColumn('did')) {
            $this->table('asteriskcdr')
                 ->addColumn('did', 'string', ['limit' => 50, 'null' => true, 'after' => 'dst'])
                 ->addIndex(['did'], ['name' => 'idx_did'])
                 ->update();
        }

        // The view reads the target from `did` first; otherwise it falls back to the old behaviour (dst).
        $this->execute($this->viewSql('coalesce(nullif(`c`.`did`, \'\'), `c`.`dst`)'));
    }

    public function down(): void
    {
        // Put the view back to its did-less form before dropping `did`.
        $this->execute($this->viewSql('`c`.`dst`'));
        if ($this->hasTable('asteriskcdr')) {
            $table = $this->table('asteriskcdr');
            if ($table->hasIndex(['did'])) {
                $table->removeIndex(['did']);
            }
            if ($table->hasColumn('did')) {
                $table->removeColumn('did');
            }
            $table->update();
        }
    }

    /** The view definition; the target expression is given in one place so up/down do not diverge. */
    private function viewSql(string $target): string
    {
        return "CREATE OR REPLACE VIEW `cdrs` AS SELECT
            `c`.`id` AS `id`,
            `c`.`uniqueid` AS `call_id`,
            `c`.`src` AS `caller_num`,
            CASE
                WHEN `c`.`lastapp` = 'ReceiveFAX' THEN 'Gelen Faks'
                WHEN `c`.`lastapp` = 'SendFAX' THEN 'Giden Faks'
                WHEN `c`.`lastapp` = 'Queue' THEN substring_index(`c`.`lastdata`, ',', 1)
                WHEN `d`.`title` IS NOT NULL THEN `d`.`title`
                WHEN `c`.`dcontext` = 'from-internal-pbx' THEN 'Dahili Görüşme'
                ELSE concat('Gelen Rota: ', {$target})
            END AS `queue_name`,
            CASE
                WHEN `c`.`accountcode` IS NOT NULL AND `c`.`accountcode` <> '' AND `c`.`accountcode` <> `c`.`src` THEN `c`.`accountcode`
                WHEN nullif(`c`.`did`, '') IS NOT NULL THEN `c`.`did`
                WHEN `c`.`dst` IS NOT NULL AND `c`.`dst` <> '' AND `c`.`dst` <> '0' AND `c`.`dst` <> `c`.`src` THEN `c`.`dst`
                ELSE NULL
            END AS `agent_extension`,
            `u`.`full_name` AS `agent_name`,
            `c`.`calldate` AS `start_time`,
            `c`.`calldate` AS `answer_time`,
            `c`.`calldate` + INTERVAL `c`.`duration` SECOND AS `end_time`,
            `c`.`duration` AS `duration`,
            `c`.`billsec` AS `billsec`,
            `c`.`disposition` AS `status`,
            CASE
                WHEN `c`.`userfield` IS NOT NULL AND `c`.`userfield` <> '' THEN `c`.`userfield`
                WHEN `c`.`lastapp` = 'ReceiveFAX' THEN substring_index(`c`.`lastdata`, ',', 1)
                ELSE ''
            END AS `recording_path`,
            `c`.`calldate` AS `created_at`
        FROM `asteriskcdr` `c`
        LEFT JOIN `sys_users` `u` ON `u`.`extension` = CASE
                WHEN `c`.`accountcode` IS NOT NULL AND `c`.`accountcode` <> '' AND `c`.`accountcode` <> `c`.`src` THEN `c`.`accountcode`
                WHEN `c`.`dst` IS NOT NULL AND `c`.`dst` <> '' AND `c`.`dst` <> '0' AND `c`.`dst` <> `c`.`src` THEN `c`.`dst`
                ELSE NULL
            END
        LEFT JOIN `pbx_dids` `d` ON `d`.`did_number` = {$target}";
    }
}
