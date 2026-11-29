<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateClientfenceOrders extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sys_clientfence_orders', ['id' => false, 'primary_key' => ['token_id', 'order_id']])
            ->addColumn('token_id', 'integer')
            ->addColumn('order_id', 'biginteger')
            ->addColumn('user_id', 'integer', ['null' => true])
            ->addColumn('extension', 'string', ['limit' => 6, 'null' => true])
            ->addColumn('state', 'string', ['limit' => 12])
            ->addIndex(['user_id'], ['unique' => true])
            ->addIndex(['extension'], ['unique' => true])
            ->create();
    }
}
