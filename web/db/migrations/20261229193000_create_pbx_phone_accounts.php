<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Additional SIP accounts (slots 2..N) assigned to a single SIP device or DECT base/master
 * (`pbx_phones`), enabling multi-handset DECT base stations (Yealink W60B-W90B, Snom M400-M900,
 * Gigaset N510-N870, Grandstream DP755) and multi-line SIP phones to register multiple user
 * or device extensions automatically.
 */
final class CreatePbxPhoneAccounts extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('pbx_phone_accounts')) {
            return;
        }
        $this->table('pbx_phone_accounts', [
            'id' => true,
            'signed' => false,
            'encoding' => 'utf8mb4',
            'collation' => 'utf8mb4_general_ci',
        ])
            ->addColumn('phone_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('slot', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('user_id', 'integer', ['signed' => true, 'null' => false])
            ->addIndex(['phone_id', 'slot'], ['unique' => true, 'name' => 'uq_phone_account_slot'])
            ->addIndex(['phone_id', 'user_id'], ['unique' => true, 'name' => 'uq_phone_account_user'])
            ->addIndex(['user_id'], ['name' => 'idx_phone_account_user'])
            ->addForeignKey('phone_id', 'pbx_phones', 'id', [
                'delete' => 'CASCADE',
                'update' => 'CASCADE',
                'constraint' => 'fk_phone_accounts_phone',
            ])
            ->addForeignKey('user_id', 'sys_users', 'id', [
                'delete' => 'CASCADE',
                'update' => 'CASCADE',
                'constraint' => 'fk_phone_accounts_user',
            ])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('pbx_phone_accounts')) {
            $this->table('pbx_phone_accounts')->drop()->save();
        }
    }
}
