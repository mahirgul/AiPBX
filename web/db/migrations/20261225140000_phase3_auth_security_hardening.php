<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Phase 3 auth & SSO security hardening:
 *  - Adds `token_epoch` to `sys_user_qr_tokens` and hashes active raw tokens at rest (SHA-256).
 *  - Creates `sys_oidc_identities` to bind immutable (provider, issuer, subject) -> user_id (blocks nOAuth).
 *  - Creates `sys_mobile_used_id_tokens` to prevent replay of mobile Google ID tokens until expiry.
 */
final class Phase3AuthSecurityHardening extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('sys_user_qr_tokens')) {
            $qr = $this->table('sys_user_qr_tokens');
            if (!$qr->hasColumn('token_epoch')) {
                $qr->addColumn('token_epoch', 'integer', [
                    'null' => false,
                    'default' => 0,
                    'after' => 'purpose',
                ])->update();

                // Synchronize active tokens with current user token_epoch and hash any legacy raw hex tokens at rest.
                $this->execute(
                    "UPDATE sys_user_qr_tokens q
                     INNER JOIN sys_users u ON u.id = q.user_id
                     SET q.token_epoch = COALESCE(u.token_epoch, 0),
                         q.token = LOWER(SHA2(q.token, 256))
                     WHERE q.used_at IS NULL AND q.expires_at > NOW()"
                );
            }
        }

        if (!$this->hasTable('sys_oidc_identities')) {
            $this->execute(
                "CREATE TABLE `sys_oidc_identities` (
                    `id` INT NOT NULL AUTO_INCREMENT,
                    `provider` VARCHAR(32) NOT NULL DEFAULT 'oidc',
                    `issuer` VARCHAR(255) NOT NULL,
                    `subject` VARCHAR(255) NOT NULL,
                    `user_id` INT NOT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `last_login_at` DATETIME NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_oidc_provider_iss_sub` (`provider`, `issuer`, `subject`),
                    KEY `idx_oidc_user_id` (`user_id`),
                    CONSTRAINT `fk_oidc_identities_user`
                        FOREIGN KEY (`user_id`) REFERENCES `sys_users` (`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }

        if (!$this->hasTable('sys_mobile_used_id_tokens')) {
            $this->execute(
                "CREATE TABLE `sys_mobile_used_id_tokens` (
                    `token_hash` CHAR(64) NOT NULL,
                    `expires_at` INT UNSIGNED NOT NULL,
                    PRIMARY KEY (`token_hash`),
                    KEY `idx_mobile_idtok_exp` (`expires_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }
    }

    public function down(): void
    {
        if ($this->hasTable('sys_mobile_used_id_tokens')) {
            $this->table('sys_mobile_used_id_tokens')->drop()->save();
        }
        if ($this->hasTable('sys_oidc_identities')) {
            $this->table('sys_oidc_identities')->drop()->save();
        }
        if ($this->hasTable('sys_user_qr_tokens')) {
            $qr = $this->table('sys_user_qr_tokens');
            if ($qr->hasColumn('token_epoch')) {
                $qr->removeColumn('token_epoch')->update();
            }
        }
    }
}
