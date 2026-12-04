<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class QueueCdrRecordingDeletions extends AbstractMigration
{
    public function change(): void
    {
        $this->table('cdr_recording_deletions', ['id' => false, 'primary_key' => ['cdr_id']])
            ->addColumn('cdr_id', 'integer')
            ->addColumn('linked_id', 'string', ['limit' => 150, 'default' => ''])
            ->addColumn('requested_by', 'integer', ['null' => true])
            ->addColumn('recordings', 'text', ['null' => true])
            ->addColumn('attempts', 'integer', ['default' => 0])
            ->addColumn('next_attempt_at', 'datetime')
            ->addIndex(['next_attempt_at'])
            ->create();
    }
}
