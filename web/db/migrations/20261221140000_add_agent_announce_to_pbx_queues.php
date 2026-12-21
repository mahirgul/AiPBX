<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds an optional announcement played to the agent who answers a queue call
 * (queues.conf "announce"), before the call is connected: "this call comes
 * from Support". The caller does not hear it. '' = none.
 */
final class AddAgentAnnounceToPbxQueues extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_queues')) {
            return;
        }
        $t = $this->table('pbx_queues');
        if (!$t->hasColumn('agent_announce')) {
            $t->addColumn('agent_announce', 'string', ['limit' => 255, 'default' => '', 'null' => false, 'after' => 'join_announce'])
              ->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('pbx_queues')) {
            return;
        }
        $t = $this->table('pbx_queues');
        if ($t->hasColumn('agent_announce')) {
            $t->removeColumn('agent_announce')->update();
        }
    }
}
