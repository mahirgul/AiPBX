<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * cc_pause_reasons.block_direct_calls: while an agent is on a break with this reason, a call
 * to their extension gets busy (forward on busy / voicemail on busy / busy tone), not only the
 * queue calls. Off by default: existing reasons keep working as before.
 */
final class AddBlockDirectCallsToCcPauseReasons extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('cc_pause_reasons')) {
            $table = $this->table('cc_pause_reasons');
            if (!$table->hasColumn('block_direct_calls')) {
                $table->addColumn('block_direct_calls', 'boolean', ['null' => false, 'default' => false, 'after' => 'auto_unpause']);
                $table->update();
            }
        }
    }

    public function down(): void
    {
        if ($this->hasTable('cc_pause_reasons')) {
            $table = $this->table('cc_pause_reasons');
            if ($table->hasColumn('block_direct_calls')) {
                $table->removeColumn('block_direct_calls');
                $table->update();
            }
        }
    }
}
