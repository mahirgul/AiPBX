<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Voicemail AI is one page now (AI Apps → Voicemail AI: Settings and History). The community plugin of the same slug
 * showed a second page with the finished summaries and its own LLM settings; the core page does all of it with the Cloud AI
 * accounts. An installation that has the community copy keeps the plugin enabled, but as the bundled one: the copy in
 * /var/lib/aipbx/plugins/ai-voicemail, its settings and its stored summaries are removed.
 */
final class RetireCommunityAiVoicemail extends AbstractMigration
{
    public function up(): void
    {
        $row = $this->fetchRow("SELECT enabled FROM sys_plugins WHERE slug = 'ai-voicemail' AND source = 'custom'");
        if (!$row) {
            return;
        }
        $this->execute("UPDATE sys_plugins SET source = 'official', name = 'Voicemail AI', version = '1.0.0' WHERE slug = 'ai-voicemail'");
        $this->execute("DELETE FROM sys_plugin_settings WHERE plugin_slug = 'ai-voicemail'");
        $this->execute("DELETE FROM sys_plugin_kv WHERE plugin_slug = 'ai-voicemail'");
        // Filesystem cleanup of /var/lib/aipbx/plugins/ai-voicemail is owned by
        // BundledPluginMigrationService::retireCommunityVoicemail(), keeping DB
        // migrations strictly decoupled from host filesystem state.
    }

    public function down(): void
    {
    }
}
