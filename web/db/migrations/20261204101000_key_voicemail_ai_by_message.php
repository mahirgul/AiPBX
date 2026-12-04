<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class KeyVoicemailAiByMessage extends AbstractMigration
{
    public function up(): void
    {
        $ai = $this->table('voicemail_ai');
        if (!$ai->hasColumn('message_key')) {
            $ai->addColumn('message_key', 'string', ['limit' => 72, 'null' => true])->update();
        }
        $this->execute("UPDATE voicemail_ai SET message_key = CONCAT('legacy:', origtime) WHERE message_key IS NULL");
        if (!$ai->hasIndex(['mailbox', 'message_key'])) {
            $ai->addIndex(['mailbox', 'message_key'], ['unique' => true])->update();
        }
        if ($ai->hasIndex(['mailbox', 'origtime'])) {
            $ai->removeIndex(['mailbox', 'origtime'])->update();
        }
        $archive = $this->table('voicemail_archive');
        if (!$archive->hasColumn('message_key')) {
            $archive->addColumn('message_key', 'string', ['limit' => 72, 'null' => true])->update();
        }
        if (!$archive->hasIndex(['mailbox', 'message_key'])) {
            $archive->addIndex(['mailbox', 'message_key'])->update();
        }
    }

    public function down(): void
    {
        throw new \RuntimeException('Voicemail transcripts can now share a mailbox and timestamp; restoring the old unique key would lose data.');
    }
}
