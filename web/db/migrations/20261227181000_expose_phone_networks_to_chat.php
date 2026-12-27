<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

require_once __DIR__ . '/../../src/db/SecurityViews.php';

/**
 * v_chat_settings also shows provision_allowed_networks (the phone networks of Phone
 * provisioning): the chat's LDAP phonebook answers only those networks, or only private
 * addresses when none are set, instead of every address that reaches port 389/636.
 */
final class ExposePhoneNetworksToChat extends AbstractMigration
{
    public function up(): void
    {
        $pdo = $this->getAdapter()->getConnection();
        if ($pdo instanceof \PDO) {
            SecurityViews::reapply($pdo);
        }
    }

    public function down(): void
    {
        // The wider view is harmless to keep: nothing to undo.
    }
}
