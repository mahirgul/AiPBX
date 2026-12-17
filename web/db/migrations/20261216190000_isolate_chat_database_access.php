<?php

use Phinx\Migration\AbstractMigration;

final class IsolateChatDatabaseAccess extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW v_chat_settings AS
            SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN (
                'chat_delete_window_minutes',
                'ldap_server_enabled', 'ldap_server_password', 'ldap_server_anonymous',
                'storage_backend', 'storage_s3_endpoint', 'storage_s3_region', 'storage_s3_bucket',
                'storage_s3_prefix', 'storage_s3_access_key', 'storage_s3_secret_key', 'storage_s3_path_style'
            )");
    }

    public function down(): void
    {
        $this->execute('DROP VIEW IF EXISTS v_chat_settings');
    }
}
