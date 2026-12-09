<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Add nullable tls_method column to pbx_transports for per-transport SIP-TLS version selection. */
final class AddTlsMethodToPbxTransports extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('pbx_transports')) {
            $transports = $this->table('pbx_transports');
            if (!$transports->hasColumn('tls_method')) {
                $transports->addColumn('tls_method', 'string', ['limit' => 16, 'null' => true, 'default' => null, 'after' => 'verify_server'])->update();
            }
        }
    }

    public function down(): void
    {
        if ($this->hasTable('pbx_transports')) {
            $transports = $this->table('pbx_transports');
            if ($transports->hasColumn('tls_method')) {
                $transports->removeColumn('tls_method')->update();
            }
        }
    }
}
