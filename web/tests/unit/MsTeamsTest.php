<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/repositories/MsTeamsRepository.php';
require_once dirname(__DIR__, 2) . '/src/services/MsTeamsService.php';

final class MsTeamsTest extends TestCase
{
    protected function setUp(): void
    {
        if (DB_NAME !== 'asterisk_test') {
            $this->fail('tests must run only on asterisk_test');
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];

        $db = getDB();
        $db->exec('DELETE FROM teams_user_mappings');
        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'teams_%'");
    }

    public function testAutomaticEventNotificationsRespectSettingsAndDestinationPolicy(): void
    {
        $sent=[];
        MsTeamsService::$webhookHttp=static function($url,$payload,$resolve) use (&$sent): array {
            $sent[]=$payload; return ['success'=>true];
        };
        $handler=require dirname(__DIR__,3).'/plugins/ms-teams/events/handler.php';
        try {
            MsTeamsRepository::saveSettings(['teams_webhook_enabled'=>'1','teams_webhook_url'=>'https://8.8.8.8/test']);
            foreach (['call.missed','fax.received','voicemail.created'] as $event) {
                $handler($event,['data'=>['caller'=>'<script>test</script>','extension'=>'101']],[]);
            }
            $this->assertCount(3,$sent);
            $this->assertSame('&lt;script&gt;test&lt;/script&gt;', $sent[0]['sections'][0]['facts'][0]['value']);
            MsTeamsRepository::saveSettings(['teams_notify_missed_calls'=>'0']);
            $handler('call.missed',[],[]); $this->assertCount(3,$sent);
            MsTeamsRepository::saveSettings(['teams_webhook_enabled'=>'0']);
            $handler('fax.received',[],[]); $this->assertCount(3,$sent);
            MsTeamsRepository::saveSettings(['teams_webhook_enabled'=>'1','teams_webhook_url'=>'https://127.0.0.1/private']);
            try { $handler('fax.received',[],[]); $this->fail('Internal webhook accepted'); }
            catch (RuntimeException $e) { $this->assertCount(3,$sent); }
        } finally { MsTeamsService::$webhookHttp=null; }
    }

    public function testDefaultSettingsContainExpectedKeys(): void
    {
        $settings = MsTeamsRepository::currentSettings();
        $this->assertArrayHasKey('teams_enabled', $settings);
        $this->assertArrayHasKey('teams_domain', $settings);
        $this->assertArrayHasKey('teams_sip_port', $settings);
        $this->assertArrayHasKey('teams_webhook_enabled', $settings);
        $this->assertArrayHasKey('teams_webhook_url', $settings);
        $this->assertSame('5061', $settings['teams_sip_port']);
    }

    public function testSaveAndRetrieveSettings(): void
    {
        $data = [
            'teams_enabled' => '1',
            'teams_domain'  => 'sbc.testdomain.com',
            'teams_sip_port' => '5061',
            'teams_sbc_name' => 'AiPBX-Test-SBC',
        ];

        $saved = MsTeamsRepository::saveSettings($data);
        $this->assertTrue($saved);

        $current = MsTeamsRepository::currentSettings();
        $this->assertSame('1', $current['teams_enabled']);
        $this->assertSame('sbc.testdomain.com', $current['teams_domain']);
        $this->assertSame('AiPBX-Test-SBC', $current['teams_sbc_name']);
    }

    public function testUserMappingCrud(): void
    {
        // 1. Ekleme
        $newMapping = [
            'extension'              => '201',
            'teams_upn'              => 'ahmet@firma.com',
            'phone_number'           => '+902129990021',
            'direct_routing_enabled' => '1',
            'notes'                  => 'Satis Muduru',
        ];

        $res = MsTeamsRepository::saveUserMapping($newMapping);
        $this->assertTrue($res['success']);
        $this->assertGreaterThan(0, $res['id']);
        $id = $res['id'];

        // 2. Bulma
        $found = MsTeamsRepository::findUserMapping($id);
        $this->assertNotNull($found);
        $this->assertSame('201', $found['extension']);
        $this->assertSame('ahmet@firma.com', $found['teams_upn']);

        // 3. Update
        $updateData = [
            'id'                     => $id,
            'extension'              => '201',
            'teams_upn'              => 'ahmet.yeni@firma.com',
            'phone_number'           => '+902129990022',
            'direct_routing_enabled' => '1',
            'notes'                  => 'Genel Mudur',
        ];
        $updateRes = MsTeamsRepository::saveUserMapping($updateData);
        $this->assertTrue($updateRes['success']);

        $updated = MsTeamsRepository::findUserMapping($id);
        $this->assertSame('ahmet.yeni@firma.com', $updated['teams_upn']);

        // 4. Silme
        $deleted = MsTeamsRepository::deleteUserMapping($id);
        $this->assertTrue($deleted);
        $this->assertNull(MsTeamsRepository::findUserMapping($id));
    }

    public function testUserMappingValidation(): void
    {
        // Empty extension
        $res1 = MsTeamsRepository::saveUserMapping([
            'extension' => '',
            'teams_upn' => 'user@firma.com',
        ]);
        $this->assertFalse($res1['success']);

        // Invalid email
        $res2 = MsTeamsRepository::saveUserMapping([
            'extension' => '202',
            'teams_upn' => 'gecersiz-eposta',
        ]);
        $this->assertFalse($res2['success']);
    }

    public function testDirectRoutingServiceValidation(): void
    {
        // Cannot be enabled while the FQDN is empty
        $res1 = MsTeamsService::saveDirectRoutingSettings([
            'teams_enabled' => '1',
            'teams_domain'  => '',
        ]);
        $this->assertFalse($res1['success']);

        // Invalid port
        $res2 = MsTeamsService::saveDirectRoutingSettings([
            'teams_enabled'  => '1',
            'teams_domain'   => 'sbc.firma.com',
            'teams_sip_port' => '999999',
        ]);
        $this->assertFalse($res2['success']);

        // Successful save
        $res3 = MsTeamsService::saveDirectRoutingSettings([
            'teams_enabled'       => '1',
            'teams_domain'        => 'sbc.firma.com',
            'teams_sip_port'      => '5061',
            'teams_tls_cert_path' => '/etc/asterisk/keys/cert.pem',
            'teams_tls_key_path'  => '/etc/asterisk/keys/key.pem',
        ]);
        $this->assertTrue($res3['success']);
        $savedCustom = MsTeamsRepository::currentSettings();
        $this->assertSame('custom', $savedCustom['teams_tls_cert_source']);
        $this->assertSame('/etc/asterisk/keys/cert.pem', $savedCustom['teams_tls_cert_path']);

        // Switching to system certificate resolves to managed Asterisk fullchain/privkey
        $resSys = MsTeamsService::saveDirectRoutingSettings([
            'teams_enabled'         => '1',
            'teams_domain'          => 'sbc.firma.com',
            'teams_sip_port'        => '5061',
            'teams_tls_cert_source' => 'system',
        ]);
        $this->assertTrue($resSys['success']);
        $savedSys = MsTeamsRepository::currentSettings();
        $this->assertSame('system', $savedSys['teams_tls_cert_source']);
        $this->assertSame(MsTeamsService::ASTERISK_CERT_PATH, $savedSys['teams_tls_cert_path']);
        $this->assertSame(MsTeamsService::ASTERISK_KEY_PATH, $savedSys['teams_tls_key_path']);

        $resolved = MsTeamsService::resolveTlsCert($savedSys);
        $this->assertSame('system', $resolved['source']);
        $this->assertSame(MsTeamsService::ASTERISK_CERT_PATH, $resolved['cert_path']);
        $this->assertIsArray($resolved['cert']);
    }

    public function testWebhookServiceValidation(): void
    {
        // With the webhook on, the URL is required
        $res1 = MsTeamsService::saveWebhookSettings([
            'teams_webhook_enabled' => '1',
            'teams_webhook_url'     => '',
        ]);
        $this->assertFalse($res1['success']);

        // Must be HTTPS instead of HTTP
        $res2 = MsTeamsService::saveWebhookSettings([
            'teams_webhook_enabled' => '1',
            'teams_webhook_url'     => 'http://webhook.insecure.com',
        ]);
        $this->assertFalse($res2['success']);

        // Successful save
        $res3 = MsTeamsService::saveWebhookSettings([
            'teams_webhook_enabled'     => '1',
            'teams_webhook_url'         => 'https://firma.webhook.office.com/webhookb2/test',
            'teams_notify_missed_calls' => '1',
            'teams_notify_voicemail'    => '1',
        ]);
        $this->assertTrue($res3['success']);
    }

    public function testPowerShellScriptGenerator(): void
    {
        $settings = [
            'teams_domain'   => 'sbc.firma.com',
            'teams_sip_port' => '5061',
        ];
        $mappings = [
            [
                'extension'              => '101',
                'teams_upn'              => 'veli@firma.com',
                'phone_number'           => '+902125550011',
                'direct_routing_enabled' => 1,
            ],
        ];

        $script = MsTeamsService::generatePowerShellScript($settings, $mappings);

        $this->assertStringContainsString('Connect-MicrosoftTeams', $script);
        $this->assertStringContainsString("New-CsOnlinePSTNGateway -Fqdn 'sbc.firma.com'", $script);
        $this->assertStringContainsString('-SipSignalingPort 5061', $script);
        $this->assertStringContainsString("Grant-CsOnlineVoiceRoutingPolicy -Identity 'veli@firma.com'", $script);
        $this->assertStringContainsString("Set-CsPhoneNumberAssignment -Identity 'veli@firma.com' -PhoneNumber '+902125550011'", $script);
    }

    public function testRbacMappingForTeamsModule(): void
    {
        $moduleKey = getModuleKeyForPage('ms_teams.php');
        $this->assertSame('ms_teams', $moduleKey);

        $modules = RoleRepository::modulesDefinition();
        $this->assertArrayHasKey('ms_teams', $modules);
        $this->assertSame('Integrations', $modules['ms_teams']['group']);

        $groups = RoleRepository::groupSlugs();
        $this->assertArrayHasKey('Integrations', $groups);
        $this->assertSame('integrations', $groups['Integrations']);
    }

    public function testWebhookValidatorAndIsolatedRunnerStayInStrictSsrfParity(): void
    {
        require_once dirname(__DIR__, 3) . '/plugins/ms-teams/service/runner.php';

        $dnsMap = [
            'webhook.office.com' => ['52.114.77.34', '2603:1036:302:4000::2'],
            'rebind.example.com' => ['52.114.77.34', '169.254.169.254'],
            'nx.example.com' => [],
        ];
        $resolver = static fn(string $host): array => $dnsMap[$host] ?? [];

        OutboundUrlGuard::$resolver = $resolver;
        try {
            $cases = [
                ['https://8.8.8.8/webhook', true, []],
                ['https://[2606:4700:4700::1111]/webhook', true, []],
                ['https://[::ffff:8.8.8.8]/webhook', true, []],
                ['https://Webhook.Office.com:8443/hook', true, ['webhook.office.com:8443:52.114.77.34,[2603:1036:302:4000::2]']],
                ['https://webhook.office.com./hook', true, ['webhook.office.com.:443:52.114.77.34,[2603:1036:302:4000::2]']],
                ['http://webhook.office.com/hook', false, []],
                ['https://webhook.office.com:0/hook', false, []],
                ['https://webhook.office.com:70000/hook', false, []],
                ['https://user:pass@webhook.office.com/hook', false, []],
                ['https://localhost/hook', false, []],
                ['https://localhost.localdomain/hook', false, []],
                ['https://localhost.localdomain./hook', false, []],
                ['https://metadata.google.internal/hook', false, []],
                ['https://metadata.google.internal./hook', false, []],
                ['https://metadata.goog/hook', false, []],
                ['https://instance-data.ec2.internal/hook', false, []],
                ['https://0x7f000001/hook', false, []],
                ['https://2130706433/hook', false, []],
                ['https://127.0.0.1/hook', false, []],
                ['https://10.0.0.5/hook', false, []],
                ['https://100.64.0.1/hook', false, []],
                ['https://100.100.100.200/hook', false, []],
                ['https://169.254.169.254/hook', false, []],
                ['https://[::1]/hook', false, []],
                ['https://[::ffff:127.0.0.1]/hook', false, []],
                ['https://[fd00:ec2::254]/hook', false, []],
                ['https://[fe80::1]/hook', false, []],
                ['https://[64:ff9b::7f00:1]/hook', false, []],
                ['https://[2001:0000:4136:e378:8000:63bf:3fff:fdd2]/hook', false, []],
                ['https://[2002:7f00:0001::1]/hook', false, []],
                ['https://rebind.example.com/hook', false, []],
                ['https://nx.example.com/hook', false, []],
            ];

            foreach ($cases as [$url, $expectedOk, $expectedResolve]) {
                $hostResolve = [];
                $runnerResolve = [];
                $hostOk = MsTeamsService::validatePublicWebhookUrl($url, $hostResolve, true);
                $runnerOk = msTeamsRunnerValidatePublicUrl($url, $runnerResolve, $resolver);

                $this->assertSame($expectedOk, $hostOk, "MsTeamsService mismatch for {$url}");
                $this->assertSame($expectedOk, $runnerOk, "ms-teams runner mismatch for {$url}");
                $this->assertSame($expectedResolve, $hostResolve, "MsTeamsService CURLOPT_RESOLVE mismatch for {$url}");
                $this->assertSame($expectedResolve, $runnerResolve, "ms-teams runner CURLOPT_RESOLVE mismatch for {$url}");
            }
        } finally {
            OutboundUrlGuard::$resolver = null;
        }
    }
}
