<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Widens pbx_phone_regions.transport from VARCHAR(5) to VARCHAR(40) so a region
 * can reference either a built-in protocol ('udp', 'tcp', 'tls') or a custom
 * transport ('custom:<name>', up to 39 characters).
 */
final class WidenPhoneRegionTransport extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_phone_regions')) {
            return;
        }
        $regions = $this->table('pbx_phone_regions');
        if ($regions->hasColumn('transport')) {
            $regions->changeColumn('transport', 'string', [
                'limit' => 40,
                'null' => false,
                'default' => '',
            ])->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('pbx_phone_regions')) {
            return;
        }
        $this->execute("UPDATE pbx_phone_regions SET transport = '' WHERE CHAR_LENGTH(transport) > 5");
        $regions = $this->table('pbx_phone_regions');
        if ($regions->hasColumn('transport')) {
            $regions->changeColumn('transport', 'string', [
                'limit' => 5,
                'null' => false,
                'default' => '',
            ])->update();
        }
    }
}
