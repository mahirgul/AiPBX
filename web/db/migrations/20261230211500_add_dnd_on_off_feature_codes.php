<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds dedicated DND activate (*78) and deactivate (*79) feature codes and
 * moves the default DND toggle code from *78 to standard *76 (issue #329),
 * without disturbing any custom codes an administrator already configured.
 */
final class AddDndOnOffFeatureCodes extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_feature_codes')) {
            return;
        }

        // Only move dnd_toggle from default *78 -> *76 when *76 is free.
        $has76 = $this->fetchRow("SELECT id FROM pbx_feature_codes WHERE code = '*76' LIMIT 1");
        if (!$has76) {
            $this->execute("UPDATE pbx_feature_codes SET code = '*76' WHERE feature_key = 'dnd_toggle' AND code = '*78'");
        }

        $hasDndOn = $this->fetchRow("SELECT id FROM pbx_feature_codes WHERE feature_key = 'dnd_on' LIMIT 1");
        $has78 = $this->fetchRow("SELECT id FROM pbx_feature_codes WHERE code = '*78' LIMIT 1");
        if (!$hasDndOn && !$has78) {
            $this->execute(
                "INSERT INTO pbx_feature_codes (feature_key, title, code, allowed_roles, is_active, created_at)
                 VALUES ('dnd_on', 'Do Not Disturb (DND) activate', '*78', NULL, 1, NOW())"
            );
        }

        $hasDndOff = $this->fetchRow("SELECT id FROM pbx_feature_codes WHERE feature_key = 'dnd_off' LIMIT 1");
        $has79 = $this->fetchRow("SELECT id FROM pbx_feature_codes WHERE code = '*79' LIMIT 1");
        if (!$hasDndOff && !$has79) {
            $this->execute(
                "INSERT INTO pbx_feature_codes (feature_key, title, code, allowed_roles, is_active, created_at)
                 VALUES ('dnd_off', 'Do Not Disturb (DND) deactivate', '*79', NULL, 1, NOW())"
            );
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('pbx_feature_codes')) {
            return;
        }
        $this->execute("DELETE FROM pbx_feature_codes WHERE feature_key IN ('dnd_on', 'dnd_off')");
        $has78 = $this->fetchRow("SELECT id FROM pbx_feature_codes WHERE code = '*78' LIMIT 1");
        if (!$has78) {
            $this->execute("UPDATE pbx_feature_codes SET code = '*78' WHERE feature_key = 'dnd_toggle' AND code = '*76'");
        }
    }
}
