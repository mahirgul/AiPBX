<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Ring groups: who to ring (member_filter). 'all' (every member, as before),
 * 'not_in_call' (skip extensions on a call) or 'idle' (only free extensions),
 * read from each extension's hint when the call reaches the group.
 */
final class AddMemberFilterToPbxRingGroups extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_ring_groups')) {
            return;
        }
        $t = $this->table('pbx_ring_groups');
        if (!$t->hasColumn('member_filter')) {
            $t->addColumn('member_filter', 'string', ['limit' => 16, 'default' => 'all', 'null' => false, 'after' => 'ring_strategy'])
              ->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('pbx_ring_groups')) {
            return;
        }
        $t = $this->table('pbx_ring_groups');
        if ($t->hasColumn('member_filter')) {
            $t->removeColumn('member_filter')->update();
        }
    }
}
