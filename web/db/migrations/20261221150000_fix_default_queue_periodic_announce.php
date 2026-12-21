<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Switches queues that still carry the legacy default periodic-announce
 * workaround ("queue-youarenext,queue-thankyou") to Asterisk's canonical
 * "queue-periodic-announce" prompt (which is included in asterisk-core-sounds-tr
 * and no longer tells callers in position 2+ that they are next in line).
 * Queues with a custom periodic_announce are left untouched.
 */
final class FixDefaultQueuePeriodicAnnounce extends AbstractMigration
{
    public function up(): void
    {
        if (
            !$this->hasTable('queues_details')
            || !$this->hasTable('pbx_queues')
            || !$this->table('pbx_queues')->hasColumn('periodic_announce')
        ) {
            return;
        }
        $this->execute(
            "UPDATE queues_details qd
               JOIN pbx_queues q ON q.queue_name = qd.id
                SET qd.data = 'queue-periodic-announce'
              WHERE qd.keyword = 'periodic-announce'
                AND qd.data = 'queue-youarenext,queue-thankyou'
                AND COALESCE(q.periodic_announce, '') = ''"
        );
    }

    public function down(): void
    {
        if (
            !$this->hasTable('queues_details')
            || !$this->hasTable('pbx_queues')
            || !$this->table('pbx_queues')->hasColumn('periodic_announce')
        ) {
            return;
        }
        $this->execute(
            "UPDATE queues_details qd
               JOIN pbx_queues q ON q.queue_name = qd.id
                SET qd.data = 'queue-youarenext,queue-thankyou'
              WHERE qd.keyword = 'periodic-announce'
                AND qd.data = 'queue-periodic-announce'
                AND COALESCE(q.periodic_announce, '') = ''"
        );
    }
}
