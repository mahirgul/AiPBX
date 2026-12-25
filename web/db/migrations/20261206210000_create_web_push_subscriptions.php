<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Browser / PWA Web Push (VAPID) subscriptions per user and extension.
 */
final class CreateWebPushSubscriptions extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('web_push_subscriptions')) {
            return;
        }

        $this->table('web_push_subscriptions')
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('extension', 'string', ['limit' => 32, 'null' => false, 'default' => ''])
            ->addColumn('endpoint', 'text', ['null' => false])
            ->addColumn('endpoint_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('p256dh', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('auth', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('user_agent', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('last_error', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('last_seen_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['endpoint_hash'], ['unique' => true, 'name' => 'uq_web_push_endpoint'])
            ->addIndex(['extension'], ['name' => 'idx_web_push_extension'])
            ->addIndex(['user_id'], ['name' => 'idx_web_push_user'])
            ->addForeignKey('user_id', 'sys_users', 'id', ['delete' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('web_push_subscriptions')) {
            $this->table('web_push_subscriptions')->drop()->save();
        }
    }
}
