<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Phase 9: Adds `available_at` backoff scheduling column and covering index to `ai_jobs`
 * so retryable AI job failures back off with exponential delay + jitter instead of hot-looping.
 */
final class Phase9AiJobBackoff extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('ai_jobs')) {
            return;
        }
        $table = $this->table('ai_jobs');
        if (!$table->hasColumn('available_at')) {
            $table->addColumn('available_at', 'datetime', [
                'null' => true,
                'after' => 'lease_expires_at',
            ]);
        }
        if (!$table->hasIndex(['status', 'available_at', 'lease_expires_at'])) {
            $table->addIndex(['status', 'available_at', 'lease_expires_at'], [
                'name' => 'idx_ai_jobs_status_avail_lease',
            ]);
        }
        $table->update();
    }

    public function down(): void
    {
        if (!$this->hasTable('ai_jobs')) {
            return;
        }
        $table = $this->table('ai_jobs');
        if ($table->hasIndexByName('idx_ai_jobs_status_avail_lease')) {
            $table->removeIndexByName('idx_ai_jobs_status_avail_lease');
        }
        if ($table->hasColumn('available_at')) {
            $table->removeColumn('available_at');
        }
        $table->update();
    }
}
