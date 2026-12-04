<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class BindMicrosoftOidcIdentities extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sys_microsoft_identity', ['id' => false, 'primary_key' => 'identity_key'])
            ->addColumn('identity_key', 'char', ['limit' => 64])
            ->addColumn('app_key', 'char', ['limit' => 64])
            ->addColumn('user_id', 'integer')
            ->addIndex(['app_key', 'user_id'], ['unique' => true])
            ->create();
    }
}
