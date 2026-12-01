<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * AuthnRequests this PBX has issued and not yet seen answered.
 *
 * RelayState carries only the request ID (the bindings spec caps it at 80 bytes), so what the ACS
 * needs to recognise the browser that started the sign-in is kept here while the request lives.
 */
final class CreateSamlPendingRequests extends AbstractMigration
{
    public function change(): void
    {
        if (!$this->hasTable('sys_saml_pending_requests')) {
            $this->table('sys_saml_pending_requests', ['id' => false, 'primary_key' => ['request_id']])
                ->addColumn('request_id', 'char', ['limit' => 33])
                ->addColumn('client_hash', 'char', ['limit' => 32])
                ->addColumn('is_mobile', 'boolean', ['default' => false])
                ->addColumn('created_at', 'datetime')
                ->addIndex(['created_at'])
                ->create();
        }
    }
}
