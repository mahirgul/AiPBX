<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/sync/SyncRingGroups.php';

/**
 * Ring groups, "Who to ring" (member_filter): every member, members not on a
 * call, or only idle members, read from each extension's hint at call time.
 */
final class RingGroupMemberFilterTest extends TestCase
{
    private const MEMBERS = [
        'Local/1001@from-internal-pbx-ortak/n' => '1001',
        'Local/1002@from-internal-pbx-ortak/n' => '1002',
        'Local/5550100@from-internal-outbound-1/n' => null,
    ];

    public function testEveryMemberKeepsTheDialplanWrittenBefore(): void
    {
        $this->assertSame(
            " same => n,Dial(Local/1001@from-internal-pbx-ortak/n&Local/1002@from-internal-pbx-ortak/n&Local/5550100@from-internal-outbound-1/n,30,tT)\n"
            . " same => n,GotoIf(\$[\"\${DIALSTATUS}\" = \"ANSWER\"]?rg_done_7)\n",
            ringGroupDialLines(7, self::MEMBERS, 'ringall', 30, 'all')
        );
        $this->assertSame(ringGroupDialLines(7, self::MEMBERS, 'ringall', 30, 'all'), ringGroupDialLines(7, self::MEMBERS, 'ringall', 30, 'nonsense'), 'an unknown filter rings everybody');
        $this->assertStringNotContainsString('EXTENSION_STATE', ringGroupDialLines(7, self::MEMBERS, 'sequential', 30, 'all'));
        $this->assertStringNotContainsString('EXTENSION_STATE', ringGroupDialLines(7, self::MEMBERS, 'random', 30, 'all'));
    }

    public function testNotInCallSkipsBusyExtensionsAndAlwaysRingsExternalNumbers(): void
    {
        $conf = ringGroupDialLines(7, self::MEMBERS, 'ringall', 30, 'not_in_call');
        $this->assertStringContainsString(
            'ExecIf($[${REGEX("^(INUSE|BUSY|RINGINUSE|HOLDINUSE|ONHOLD)$" ${EXTENSION_STATE(1001@from-internal-pbx-ortak)})} = 0]?Set(RG_DIAL_7=${RG_DIAL_7}&Local/1001@from-internal-pbx-ortak/n))',
            $conf
        );
        $this->assertStringContainsString(' same => n,Set(RG_DIAL_7=${RG_DIAL_7}&Local/5550100@from-internal-outbound-1/n)', $conf, 'no state for an external number: always added');
        $this->assertStringContainsString('GotoIf($["${RG_DIAL_7}" = ""]?rg_none_7)', $conf, 'nobody left: straight to the fallback');
        $this->assertStringContainsString('Set(RG_DIAL_7=${RG_DIAL_7:1})', $conf);
        $this->assertStringContainsString('Dial(${RG_DIAL_7},30,tT)', $conf);
        $this->assertStringContainsString('(rg_none_7),NoOp(', $conf);
        $this->assertLessThan(strpos($conf, 'Dial('), strpos($conf, 'rg_none_7)'), 'the empty check comes before the Dial');
    }

    public function testIdleRingsOnlyExtensionsThatAreNotInUse(): void
    {
        $conf = ringGroupDialLines(7, self::MEMBERS, 'ringall', 30, 'idle');
        $this->assertStringContainsString('ExecIf($["${EXTENSION_STATE(1002@from-internal-pbx-ortak)}" = "NOT_INUSE"]?Set(RG_DIAL_7=${RG_DIAL_7}&Local/1002@from-internal-pbx-ortak/n))', $conf);
        $this->assertStringNotContainsString('REGEX', $conf);
    }

    public function testSequentialChecksEachMemberBeforeItsTurn(): void
    {
        $conf = ringGroupDialLines(7, self::MEMBERS, 'sequential', 30, 'not_in_call');
        $lines = explode("\n", trim($conf));
        $this->assertStringContainsString('GotoIf($[${REGEX(', $lines[0]);
        $this->assertStringContainsString('?:rg_skip_7_1)', $lines[0]);
        $this->assertSame(' same => n,Dial(Local/1001@from-internal-pbx-ortak/n,10,tT)', $lines[1], 'ring time split between the three members');
        $this->assertStringContainsString('(rg_skip_7_1),NoOp()', $lines[3]);
        $this->assertSame(2, substr_count($conf, 'EXTENSION_STATE'), 'the external number is not checked');
    }

    public function testRandomPicksAmongTheMembersLeft(): void
    {
        $conf = ringGroupDialLines(7, self::MEMBERS, 'random', 30, 'idle');
        $this->assertStringContainsString('Set(RG_DIAL_7=${CUT(RG_DIAL_7,&,${RAND(1,${FIELDQTY(RG_DIAL_7,&)})})})', $conf);
        $this->assertStringContainsString('Dial(${RG_DIAL_7},30,tT)', $conf);
    }

    public function testServiceStoresTheFilterAndKeepsItWhenNotSent(): void
    {
        require_once dirname(__DIR__, 2) . '/src/services/RingGroupService.php';
        require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
        $db = getDB();
        $sessionBackup = $_SESSION;
        $_SESSION['csrf_token'] = 'rg-filter-test';
        $_SESSION['user_id'] = null;
        $base = ['csrf_token' => 'rg-filter-test', 'group_number' => '7791', 'name' => 'Filter Test', 'numbers_list' => '1001,1002'];
        try {
            $res = RingGroupService::saveRingGroup($base + ['id' => 0, 'member_filter' => 'not_in_call']);
            $this->assertTrue($res['success'], $res['error'] ?? '');
            $id = (int) $db->query("SELECT id FROM pbx_ring_groups WHERE group_number = '7791'")->fetchColumn();
            $this->assertSame('not_in_call', $db->query("SELECT member_filter FROM pbx_ring_groups WHERE id = {$id}")->fetchColumn());

            // Not sent, unknown or not a string: the stored value stays.
            foreach ([[], ['member_filter' => 'nobody'], ['member_filter' => ['idle']]] as $extra) {
                $res = RingGroupService::saveRingGroup($base + ['id' => $id] + $extra);
                $this->assertTrue($res['success'], $res['error'] ?? '');
                $this->assertSame('not_in_call', $db->query("SELECT member_filter FROM pbx_ring_groups WHERE id = {$id}")->fetchColumn());
            }
            $res = RingGroupService::saveRingGroup($base + ['id' => $id, 'member_filter' => 'idle']);
            $this->assertSame('idle', $db->query("SELECT member_filter FROM pbx_ring_groups WHERE id = {$id}")->fetchColumn());
        } finally {
            $_SESSION = $sessionBackup;
            $db->exec("DELETE FROM pbx_ring_groups WHERE group_number = '7791'");
            $db->exec('DELETE FROM sys_pending_sync');
        }
    }
}
