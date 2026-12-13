<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Creates pbx_appointments for AI voice-agent and portal appointment booking
 * with server-side calendar clash detection.
 */
final class CreatePbxAppointments extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('pbx_appointments')) {
            return;
        }
        $this->table('pbx_appointments')
            ->addColumn('title', 'string', ['limit' => 160, 'null' => false, 'default' => ''])
            ->addColumn('customer_name', 'string', ['limit' => 120, 'null' => false, 'default' => ''])
            ->addColumn('customer_phone', 'string', ['limit' => 40, 'null' => false, 'default' => ''])
            ->addColumn('assigned_extension', 'string', ['limit' => 20, 'null' => false, 'default' => ''])
            ->addColumn('starts_at', 'datetime', ['null' => false])
            ->addColumn('ends_at', 'datetime', ['null' => false])
            ->addColumn('status', 'string', ['limit' => 20, 'null' => false, 'default' => 'scheduled'])
            ->addColumn('notes', 'text', ['null' => true, 'default' => null])
            ->addColumn('source', 'string', ['limit' => 32, 'null' => false, 'default' => 'ai_voice'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['assigned_extension', 'starts_at', 'ends_at'], ['name' => 'idx_appt_ext_range'])
            ->addIndex(['status', 'starts_at'], ['name' => 'idx_appt_status_start'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('pbx_appointments')) {
            $this->table('pbx_appointments')->drop()->save();
        }
    }
}
