<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * When a phone first fetched its file through its own URL (the one with its token).
 * From then on the MAC file name is refused for that phone: whoever knows its MAC
 * (printed on the box, seen in the LAN) can no longer read its SIP password from an
 * allowed network. NULL = never: the MAC name still works (zero-touch provisioning).
 * A new URL (regenerateToken) clears it.
 */
final class AddTokenUsedAtToPbxPhones extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_phones')) {
            return;
        }
        $table = $this->table('pbx_phones');
        if (!$table->hasColumn('token_used_at')) {
            $table->addColumn('token_used_at', 'datetime', ['null' => true, 'default' => null, 'after' => 'token'])
                ->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('pbx_phones')) {
            return;
        }
        $table = $this->table('pbx_phones');
        if ($table->hasColumn('token_used_at')) {
            $table->removeColumn('token_used_at')->update();
        }
    }
}
