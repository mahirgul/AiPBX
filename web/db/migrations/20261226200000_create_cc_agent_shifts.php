<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * cc_agent_shifts: a queue agent's working time, from signing in to the web interface to
 * signing out (or to their last activity when the session ran out). AgentShiftService.
 */
final class CreateCcAgentShifts extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('cc_agent_shifts')) {
            return;
        }
        $this->table('cc_agent_shifts', ['id' => true, 'encoding' => 'utf8mb4', 'collation' => 'utf8mb4_general_ci'])
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('agent_extension', 'string', ['limit' => 20, 'null' => false])
            ->addColumn('agent_name', 'string', ['limit' => 100, 'null' => true, 'default' => null])
            ->addColumn('start_time', 'datetime', ['null' => false])
            ->addColumn('end_time', 'datetime', ['null' => true, 'default' => null])
            // logout | idle (the session ran out: ended at the last activity) | null while open
            ->addColumn('end_reason', 'string', ['limit' => 16, 'null' => true, 'default' => null])
            ->addColumn('status', 'string', ['limit' => 8, 'null' => false, 'default' => 'OPEN'])
            ->addIndex(['agent_extension', 'status'], ['name' => 'idx_shift_agent_status'])
            ->addIndex(['start_time'], ['name' => 'idx_shift_start'])
            ->addIndex(['status'], ['name' => 'idx_shift_status'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('cc_agent_shifts')) {
            $this->table('cc_agent_shifts')->drop()->save();
        }
    }
}
