<?php
use Phinx\Migration\AbstractMigration;

final class AddStaticMembersToPbxQueues extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('pbx_queues');
        if (!$table->hasColumn('static_members_json')) {
            $table->addColumn('static_members_json', 'text', [
                'null' => true,
                'default' => null,
                'after' => 'members_json',
                'comment' => 'Statik kuyruk temsilcileri (kuyruktan cikamaz, sadece mola alabilir)',
            ])->update();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('pbx_queues')) {
            $table = $this->table('pbx_queues');
            if ($table->hasColumn('static_members_json')) {
                $table->removeColumn('static_members_json')->update();
            }
        }
    }
}
