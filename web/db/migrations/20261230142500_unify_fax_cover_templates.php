<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Promotes legacy per-user rows in pbx_fax_cover_templates (user_id IS NOT NULL)
 * to unified shared cover templates (user_id = NULL) so all cover templates are
 * managed in one place (Fax Settings -> Fax Cover Page) and shared across every
 * Fax Unit and Send Fax screen.
 */
final class UnifyFaxCoverTemplates extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_fax_cover_templates') || !$this->table('pbx_fax_cover_templates')->hasColumn('user_id')) {
            return;
        }

        $pdo = $this->getAdapter()->getConnection();
        $existing = $pdo->query('SELECT name FROM pbx_fax_cover_templates WHERE user_id IS NULL')->fetchAll(\PDO::FETCH_COLUMN);
        $used = [];
        foreach ($existing as $name) {
            $used[mb_strtolower((string) $name, 'UTF-8')] = true;
        }

        $rows = $pdo->query('SELECT id, name FROM pbx_fax_cover_templates WHERE user_id IS NOT NULL ORDER BY id ASC')->fetchAll(\PDO::FETCH_ASSOC);
        $upd = $pdo->prepare('UPDATE pbx_fax_cover_templates SET user_id = NULL, name = ? WHERE id = ?');
        foreach ($rows as $row) {
            $base = trim((string) ($row['name'] ?? ''));
            if ($base === '') {
                $base = 'Template #' . (int) $row['id'];
            }
            $candidate = mb_substr($base, 0, 60);
            $suffix = 2;
            while (isset($used[mb_strtolower($candidate, 'UTF-8')])) {
                $tag = ' (' . $suffix++ . ')';
                $candidate = mb_substr($base, 0, max(1, 60 - mb_strlen($tag, 'UTF-8'))) . $tag;
            }
            $used[mb_strtolower($candidate, 'UTF-8')] = true;
            $upd->execute([$candidate, (int) $row['id']]);
        }
    }

    public function down(): void
    {
        // Data-only unification into shared templates (user_id = NULL); intentionally no-op on rollback.
    }
}
