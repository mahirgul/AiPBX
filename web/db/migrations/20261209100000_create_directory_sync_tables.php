<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Directory User Lifecycle Sync (Entra ID / Microsoft Graph & LDAP / AD).
 * Stores encrypted directory connector configs (`sys_directory_sources`) and
 * stable upstream-to-local user mappings (`sys_directory_links`).
 */
final class CreateDirectorySyncTables extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('sys_directory_sources')) {
            $this->table('sys_directory_sources', [
                'id' => true,
                'primary_key' => ['id'],
                'signed' => false,
                'collation' => 'utf8mb4_unicode_ci',
                'encoding' => 'utf8mb4',
            ])
                ->addColumn('name', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('provider', 'string', ['limit' => 16, 'null' => false])
                ->addColumn('config_json', 'text', ['null' => false])
                ->addColumn('secret_encrypted', 'text', ['null' => true, 'default' => null])
                ->addColumn('default_role', 'string', ['limit' => 64, 'null' => false, 'default' => 'user'])
                ->addColumn('sync_extensions', 'boolean', ['null' => false, 'default' => false])
                ->addColumn('deactivate_missing', 'boolean', ['null' => false, 'default' => true])
                ->addColumn('interval_minutes', 'integer', ['signed' => false, 'null' => false, 'default' => 60])
                ->addColumn('is_active', 'boolean', ['null' => false, 'default' => true])
                ->addColumn('last_sync_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('last_sync_status', 'string', ['limit' => 32, 'null' => true, 'default' => null])
                ->addColumn('last_sync_summary', 'text', ['null' => true, 'default' => null])
                ->addColumn('created_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
                ->addColumn('updated_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['is_active'], ['name' => 'idx_dir_sources_active'])
                ->addIndex(['provider'], ['name' => 'idx_dir_sources_provider'])
                ->create();
        }

        if (!$this->hasTable('sys_directory_links')) {
            $this->table('sys_directory_links', [
                'id' => true,
                'primary_key' => ['id'],
                'signed' => false,
                'collation' => 'utf8mb4_unicode_ci',
                'encoding' => 'utf8mb4',
            ])
                ->addColumn('source_id', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('external_id', 'string', ['limit' => 191, 'null' => false])
                ->addColumn('user_id', 'integer', ['null' => false])
                ->addColumn('upstream_enabled', 'boolean', ['null' => false, 'default' => true])
                ->addColumn('last_seen_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('synced_hash', 'char', ['limit' => 64, 'null' => false, 'default' => ''])
                ->addIndex(['source_id', 'external_id'], ['unique' => true, 'name' => 'uq_dir_source_ext'])
                ->addIndex(['user_id'], ['name' => 'idx_dir_link_user'])
                ->addForeignKey('source_id', 'sys_directory_sources', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
                ->addForeignKey('user_id', 'sys_users', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('sys_directory_links')) {
            $this->table('sys_directory_links')->drop()->save();
        }
        if ($this->hasTable('sys_directory_sources')) {
            $this->table('sys_directory_sources')->drop()->save();
        }
    }
}
