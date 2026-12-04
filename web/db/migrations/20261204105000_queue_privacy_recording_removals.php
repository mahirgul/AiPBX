<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class QueuePrivacyRecordingRemovals extends AbstractMigration
{
    public function change(): void
    {
        $this->table('privacy_recording_removals', ['id' => false, 'primary_key' => ['path_hash']])
            ->addColumn('path_hash', 'string', ['limit' => 64])
            ->addColumn('recording_path', 'text')
            ->addColumn('retention_cutoff', 'datetime', ['null' => true])
            ->addColumn('attempts', 'integer', ['default' => 0])
            ->addColumn('next_attempt_at', 'datetime')
            ->addIndex(['next_attempt_at'])
            ->create();

        $this->table('privacy_recording_subjects', ['id' => false, 'primary_key' => ['subject_key', 'path_hash']])
            ->addColumn('subject_key', 'string', ['limit' => 64])
            ->addColumn('path_hash', 'string', ['limit' => 64])
            ->addIndex(['path_hash'])
            ->addForeignKey('path_hash', 'privacy_recording_removals', 'path_hash', ['delete' => 'CASCADE'])
            ->create();
    }
}
