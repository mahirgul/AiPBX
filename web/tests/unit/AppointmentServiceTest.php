<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/services/ai/AppointmentService.php';
require_once dirname(__DIR__, 2) . '/src/services/ai/PbxToolRegistry.php';

final class AppointmentServiceTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        Fixtures::load();
        $this->db = getDB();
        $this->db->exec('DELETE FROM pbx_appointments');
    }

    protected function tearDown(): void
    {
        $this->db->exec('DELETE FROM pbx_appointments');
    }

    public function testParseSlotValidatesFormatAndDurationBounds(): void
    {
        [$startsAt, $endsAt] = AppointmentService::parseSlot('2027-06-15 14:30', 45);
        $this->assertSame('2027-06-15 14:30:00', $startsAt);
        $this->assertSame('2027-06-15 15:15:00', $endsAt);

        $this->expectException(\InvalidArgumentException::class);
        AppointmentService::parseSlot('not-a-date', 30);
    }

    public function testBookPreventsOverlappingClashAndAllowsCancel(): void
    {
        $avail = AppointmentService::checkAvailability('2027-06-15', 30, '1001');
        $this->assertSame(0, $avail['booked_count']);
        $this->assertContains('10:00', $avail['available_slots']);

        $booked = AppointmentService::book([
            'title' => 'Dental checkup',
            'customer_name' => 'Ayse Kaya',
            'customer_phone' => '05321112233',
            'assigned_extension' => '1001',
            'starts_at' => '2027-06-15 10:00',
            'duration_minutes' => 30,
        ]);
        $this->assertTrue($booked['ok']);
        $id = (int) $booked['appointment']['id'];
        $this->assertGreaterThan(0, $id);

        // Overlapping slot (10:15 - 10:45) must clash
        $clash = AppointmentService::book([
            'title' => 'Second visit',
            'customer_name' => 'Ali',
            'assigned_extension' => '1001',
            'starts_at' => '2027-06-15 10:15',
            'duration_minutes' => 30,
        ]);
        $this->assertFalse($clash['ok']);
        $this->assertCount(1, $clash['clashes']);

        // Adjacent slot (10:30 - 11:00) must succeed
        $adjacent = AppointmentService::book([
            'title' => 'Follow-up',
            'customer_name' => 'Mehmet',
            'assigned_extension' => '1001',
            'starts_at' => '2027-06-15 10:30',
            'duration_minutes' => 30,
        ]);
        $this->assertTrue($adjacent['ok']);

        // Confirm and cancel lifecycle
        $confirmRes = AppointmentService::confirm($id);
        $this->assertTrue($confirmRes['ok']);
        $list = AppointmentService::listUpcoming('1001');
        $this->assertCount(2, $list);
        $this->assertSame('confirmed', $list[0]['status']);

        $cancelRes = AppointmentService::cancel($id);
        $this->assertTrue($cancelRes['ok']);
        $availAfterCancel = AppointmentService::checkAvailability('2027-06-15', 30, '1001');
        $this->assertSame(1, $availAfterCancel['booked_count']);
        $this->assertContains('10:00', $availAfterCancel['available_slots']);
    }

    public function testPbxToolRegistryAppointmentTools(): void
    {
        $names = array_column(PbxToolRegistry::all(), 'name');
        $this->assertContains('appointment_check_availability', $names);
        $this->assertContains('appointment_book', $names);
        $this->assertContains('appointment_list', $names);
        $this->assertContains('appointment_cancel', $names);

        $bookRes = PbxToolRegistry::execute('appointment_book', [
            'title' => 'Voice AI Booking',
            'customer_name' => 'Zeynep',
            'assigned_extension' => '1002',
            'starts_at' => '2027-07-01 09:00',
            'duration_minutes' => 30,
            'confirmed' => true,
        ], ['caller' => '05551234567']);
        $this->assertTrue($bookRes['ok'], $bookRes['text']);

        $checkRes = PbxToolRegistry::execute('appointment_check_availability', [
            'date' => '2027-07-01',
            'duration_minutes' => 30,
            'extension' => '1002',
        ], []);
        $this->assertTrue($checkRes['ok'], $checkRes['text']);
        $this->assertStringNotContainsString('09:00', $checkRes['text']);

        // Unauthenticated external caller with no caller phone must be denied list/cancel (IDOR guard)
        $anonList = PbxToolRegistry::execute('appointment_list', [
            'extension' => '1002',
        ], []);
        $this->assertFalse($anonList['ok']);

        $listRes = PbxToolRegistry::execute('appointment_list', [
            'extension' => '1002',
        ], ['caller' => '05551234567']);
        $this->assertTrue($listRes['ok'], $listRes['text']);
        $this->assertStringContainsString('Voice AI Booking', $listRes['text']);

        $rowId = (int) $this->db->query("SELECT id FROM pbx_appointments WHERE assigned_extension = '1002'")->fetchColumn();
        $this->assertGreaterThan(0, $rowId);

        $anonCancel = PbxToolRegistry::execute('appointment_cancel', [
            'id' => $rowId,
            'confirmed' => true,
        ], []);
        $this->assertFalse($anonCancel['ok']);

        $wrongCallerCancel = PbxToolRegistry::execute('appointment_cancel', [
            'id' => $rowId,
            'confirmed' => true,
        ], ['caller' => '05559999999']);
        $this->assertFalse($wrongCallerCancel['ok']);

        $cancelRes = PbxToolRegistry::execute('appointment_cancel', [
            'id' => $rowId,
            'confirmed' => true,
        ], ['caller' => '05551234567']);
        $this->assertTrue($cancelRes['ok'], $cancelRes['text']);
    }
}
