<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds selectable timeout closing announcements (`fallback_announcements_json` +
 * `fallback_random`) to `pbx_queues` and migrates any legacy `closed_msg` rows
 * to the canonical `announcement` timeout action.
 */
final class AddQueueFallbackAnnouncements extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('pbx_queues');
        $changed = false;
        if (!$table->hasColumn('fallback_announcements_json')) {
            $table->addColumn('fallback_announcements_json', 'text', [
                'null' => true,
                'default' => null,
                'after' => 'fallback_target',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('fallback_random')) {
            $table->addColumn('fallback_random', 'boolean', [
                'null' => false,
                'default' => false,
                'after' => 'fallback_announcements_json',
            ]);
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }

        // Normalize any legacy 'closed_msg' rows to 'announcement'; preserve
        // custom/closed when that announcement exists in pbx_announcements.
        $hasClosed = $this->fetchRow("SELECT 1 FROM pbx_announcements WHERE audio_file = 'custom/closed' LIMIT 1");
        if (!empty($hasClosed)) {
            $this->execute(
                "UPDATE pbx_queues
                 SET fallback_action = 'announcement',
                     fallback_announcements_json = COALESCE(fallback_announcements_json, '[\"custom/closed\"]')
                 WHERE fallback_action = 'closed_msg'"
            );
        } else {
            $this->execute(
                "UPDATE pbx_queues
                 SET fallback_action = 'announcement'
                 WHERE fallback_action = 'closed_msg'"
            );
        }
    }

    public function down(): void
    {
        $table = $this->table('pbx_queues');
        $changed = false;
        if ($table->hasColumn('fallback_random')) {
            $table->removeColumn('fallback_random');
            $changed = true;
        }
        if ($table->hasColumn('fallback_announcements_json')) {
            $table->removeColumn('fallback_announcements_json');
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }
}
