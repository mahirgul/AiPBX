<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateAiMemoriesTable extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('ai_memories')) {
            $this->execute(
                "CREATE TABLE ai_memories (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    scope VARCHAR(16) NOT NULL,
                    entity_key VARCHAR(64) NOT NULL,
                    fact_text VARCHAR(500) NOT NULL,
                    category VARCHAR(32) NOT NULL DEFAULT 'fact',
                    embedding_json MEDIUMTEXT NULL,
                    dimensions INT UNSIGNED NOT NULL DEFAULT 0,
                    source_ref VARCHAR(64) NULL,
                    hit_count INT UNSIGNED NOT NULL DEFAULT 0,
                    last_used_at DATETIME NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    expires_at DATETIME NULL,
                    KEY idx_am_scope_entity (scope, entity_key, updated_at),
                    KEY idx_am_expires (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS ai_memories');
    }
}
