<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Extra settings of one desk phone: "name = value" lines written into its own file on top of
 * its model's (pbx_phone_model_settings), PhoneModelSettingsService::forPhone().
 */
final class AddExtraSettingsToPbxPhones extends AbstractMigration
{
    public function up(): void
    {
        $t = $this->table('pbx_phones');
        if (!$t->hasColumn('extra_settings')) {
            $t->addColumn('extra_settings', 'text', ['null' => true, 'default' => null])->update();
        }
    }

    public function down(): void
    {
        $t = $this->table('pbx_phones');
        if ($t->hasColumn('extra_settings')) {
            $t->removeColumn('extra_settings')->update();
        }
    }
}
