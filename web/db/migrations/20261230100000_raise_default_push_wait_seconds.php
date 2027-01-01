<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Raises the default push wake wait window from 8s to 15s for installations
 * still using the old default value, giving sleeping iOS PushKit/APNs devices
 * enough time to wake and complete WSS + SIP REGISTER without cutting off calls.
 * Admin-customized values other than '8' are left untouched.
 */
final class RaiseDefaultPushWaitSeconds extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('sys_settings')) {
            return;
        }
        $this->execute("UPDATE sys_settings SET setting_value = '15' WHERE setting_key = 'push_wait_seconds' AND setting_value = '8'");
    }

    public function down(): void
    {
        if (!$this->hasTable('sys_settings')) {
            return;
        }
        $this->execute("UPDATE sys_settings SET setting_value = '8' WHERE setting_key = 'push_wait_seconds' AND setting_value = '15'");
    }
}
