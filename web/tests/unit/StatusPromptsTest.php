<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/services/SoundService.php';

/**
 * Spoken call status (PBX settings → Ringtone): saving the switches, members of queues and
 * ring groups, and the no-answer sentence in languages that lack it.
 */
final class StatusPromptsTest extends TestCase
{
    use \ResetsSuperglobals;

    /** @return string the [sub-status-prompt] context of a freshly generated general dialplan */
    private function statusContext(): string
    {
        syncGeneralDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');
        $this->assertSame(1, preg_match('/^\[sub-status-prompt\]\n(.*?)\n\n/ms', $conf, $m), 'the context is generated');
        return $m[1];
    }

    public function testSavingTheRingTabMarksTheDialplanForApply(): void
    {
        $db = getDB();
        $_SESSION['csrf_token'] = 'status-prompt-csrf';
        $db->exec("DELETE FROM sys_pending_sync WHERE entity_id = 'status_prompts'");
        try {
            $res = SoundService::saveRingSettings([
                'csrf_token' => 'status-prompt-csrf',
                'status_prompt_busy' => '1', 'status_prompt_noanswer' => '1', 'status_prompt_unavail' => '0',
            ]);
            $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));
            $this->assertSame('1', getSystemSetting('status_prompt_busy', '0'));
            $this->assertSame('0', getSystemSetting('status_prompt_unavail', '0'));
            $pending = $db->query("SELECT domain FROM sys_pending_sync WHERE entity_id = 'status_prompts'")->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame(['general_dialplan'], $pending, 'Apply regenerates the extensions\' dialplan');
        } finally {
            $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'status_prompt_%'");
            $db->exec("DELETE FROM sys_pending_sync WHERE entity_id = 'status_prompts'");
        }
    }

    public function testQueueAndRingGroupMembersAreSkippedLikeTheirVoicemail(): void
    {
        $ctx = $this->statusContext();
        $skip = 'GotoIf($["${SKIP_VM}" = "1" & "${BLINDTRANSFER}" = ""]?done)';
        $this->assertStringContainsString($skip, $ctx);
        $this->assertLessThan(strpos($ctx, 'Progress()'), strpos($ctx, $skip), 'skipped before any early media is sent');
        // The same flag the members' voicemail obeys (queues and ring groups set __SKIP_VM=1).
        $this->assertStringContainsString('Set(__SKIP_VM=1)', (string) file_get_contents(dirname(__DIR__, 2) . '/src/sync/SyncRingGroups.php'));
        $this->assertStringContainsString('Set(__SKIP_VM=1)', (string) file_get_contents(dirname(__DIR__, 2) . '/src/sync/DialplanDestinationBuilder.php'));
    }

    public function testTheNoAnswerSentenceIsChosenPerLanguage(): void
    {
        $ctx = $this->statusContext();
        $this->assertStringContainsString('(noans),Set(LOCAL(SP_NOANS)=number-not-answering)', $ctx);
        $this->assertStringContainsString('Playback(${SP_NOANS}&please-try-again,noanswer)', $ctx);

        $base = sys_get_temp_dir() . '/sp-sounds-' . bin2hex(random_bytes(4));
        $files = ['en/number-not-answering.wav', 'en/vm-nobodyavail.wav', 'es/vm-nobodyavail.wav',
            'es_MX/vm-nobodyavail.gsm', 'fr/other.wav', 'tr/number-not-answering.ulaw'];
        foreach ($files as $f) {
            @mkdir(dirname("{$base}/{$f}"), 0777, true);
            touch("{$base}/{$f}");
        }
        try {
            // Spanish (any format) lacks the sentence and has the fallback; French has neither and
            // keeps the default; a code that is not a language code never reaches the dialplan.
            $this->assertSame(['es', 'es_MX'], statusPromptNoAnswerFallbacks(['en', 'es', 'es_MX', 'fr', 'tr', 'x"y'], [$base]));
            $this->assertSame([], statusPromptNoAnswerFallbacks(['en'], [$base, sys_get_temp_dir() . '/sp-none']));
        } finally {
            foreach ($files as $f) {
                @unlink("{$base}/{$f}");
                @rmdir(dirname("{$base}/{$f}"));
            }
            @rmdir($base);
        }
    }
}
