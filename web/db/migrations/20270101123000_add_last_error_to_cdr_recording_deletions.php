<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddLastErrorToCdrRecordingDeletions extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('cdr_recording_deletions');
        if (!$table->hasColumn('last_error')) {
            $table->addColumn('last_error', 'string', [
                'limit' => 255,
                'null' => true,
                'after' => 'attempts',
            ])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('cdr_recording_deletions');
        if ($table->hasColumn('last_error')) {
            $table->removeColumn('last_error')->update();
        }
    }
}
