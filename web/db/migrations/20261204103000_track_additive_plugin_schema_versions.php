<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class TrackAdditivePluginSchemaVersions extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sys_plugin_schema_versions', ['id' => false, 'primary_key' => ['plugin_slug', 'version']])
            ->addColumn('plugin_slug', 'string', ['limit' => 64])
            ->addColumn('version', 'integer')
            ->addColumn('checksum', 'char', ['limit' => 64])
            ->addColumn('applied_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->create();
    }
}
