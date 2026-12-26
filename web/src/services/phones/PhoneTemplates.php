<?php
require_once __DIR__ . '/YealinkTemplate.php';
require_once __DIR__ . '/GrandstreamTemplate.php';
require_once __DIR__ . '/FanvilTemplate.php';
require_once __DIR__ . '/SnomTemplate.php';
require_once __DIR__ . '/CiscoSpaTemplate.php';
require_once __DIR__ . '/CiscoCallManagerTemplate.php';
require_once __DIR__ . '/CiscoMppTemplate.php';
require_once __DIR__ . '/PolyTemplate.php';
require_once __DIR__ . '/NecTemplate.php';
require_once __DIR__ . '/GigasetTemplate.php';

/** The template of each vendor. */
final class PhoneTemplates
{
    public static function forVendor(string $vendor): ?PhoneTemplate
    {
        return match ($vendor) {
            'yealink' => new YealinkTemplate(),
            'grandstream' => new GrandstreamTemplate(),
            'fanvil' => new FanvilTemplate(),
            'snom' => new SnomTemplate(),
            'cisco' => new CiscoSpaTemplate(),
            'cisco-cm' => new CiscoCallManagerTemplate(),
            'cisco-mpp' => new CiscoMppTemplate(),
            'poly' => new PolyTemplate(),
            'nec' => new NecTemplate(),
            'gigaset' => new GigasetTemplate(),
            default => null,
        };
    }

    public static function forModel(string $model): ?PhoneTemplate
    {
        return self::forVendor(PhoneModels::vendorOf($model));
    }

    /** @return PhoneTemplate[] */
    public static function all(): array
    {
        return array_values(array_filter(array_map([self::class, 'forVendor'], array_keys(PhoneModels::VENDORS))));
    }
}
