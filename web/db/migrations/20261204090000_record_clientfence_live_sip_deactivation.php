<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class RecordClientfenceLiveSipDeactivation extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sys_clientfence_orders')
            ->addColumn('live_sip_deactivation', 'string', ['limit' => 12, 'null' => true])
            ->update();
    }
}
