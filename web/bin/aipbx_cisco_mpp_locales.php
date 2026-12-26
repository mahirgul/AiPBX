#!/usr/bin/env php
<?php
/**
 * Display languages of Cisco Multiplatform (MPP / 3PCC) phones (docs/cisco-mpp.md).
 *
 *   aipbx_cisco_mpp_locales.php    list the language files in the Locales folder, then
 *                                  say for every Cisco MPP phone which language it gets,
 *                                  from which file, or why it stays in English
 *
 * Read only: it changes nothing and sends nothing to a phone. A phone picks up a language
 * at its next resync (↻ on the Phones page) once its file is in the folder.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/helpers.php';
require_once dirname(__DIR__) . '/src/services/PhoneProvisionService.php';

foreach (array_slice($argv ?? [], 1) as $arg) {
    $usage = "usage: aipbx_cisco_mpp_locales.php\n";
    fwrite($arg === '-h' || $arg === '--help' ? STDOUT : STDERR, $usage);
    exit($arg === '-h' || $arg === '--help' ? 0 : 2);
}

$dir = CiscoMppLocales::dir();
$files = CiscoMppLocales::files();
printf("Locales folder: %s%s\n", $dir, is_dir($dir) ? '' : ' (missing: create it and extract Cisco\'s locale package there)');
foreach ($files as $f) {
    printf("  %-40s %s %s %s\n", $f['name'], $f['locale'], $f['series'], $f['version']);
}
if ($files === []) {
    fwrite(STDOUT, "  no language files: every Cisco MPP phone shows English\n");
}

$settings = PhoneProvisionService::settings();
$count = 0;
foreach (PhoneProvisionService::listPhones() as $phone) {
    if (PhoneModels::vendorOf((string) $phone['model']) !== 'cisco-mpp') {
        continue;
    }
    $count++;
    require_once dirname(__DIR__) . '/src/services/PhoneRegionService.php';
    $s = PhoneRegionService::apply($settings, PhoneRegionService::forPhone($phone));
    $firmware = CiscoMppLocales::firmwareFromUserAgent((string) ($phone['last_user_agent'] ?? ''));
    $pick = CiscoMppLocales::pick((string) $s['provision_language'], (string) $phone['model'], $firmware);
    $what = match ($pick['state']) {
        'ready' => $pick['name'] . ' from ' . $pick['dictionary'] . ($pick['font'] !== '' ? ' + ' . $pick['font'] : '')
            . ($pick['english'] === '' ? ' (add en-US_' . CiscoMppLocales::series((string) $phone['model']) . '-<version>.xml too)' : ''),
        'missing' => 'English: no ' . $pick['locale'] . '_' . CiscoMppLocales::series((string) $phone['model']) . '-<version>.xml in the folder',
        'no_font' => 'English: ' . $pick['name'] . ' also needs its .ttf font',
        default => 'English',
    };
    printf("%-17s %-16s firmware %-10s %s\n", PhoneModels::formatMac((string) $phone['mac']), $phone['model'], $firmware === '' ? '?' : $firmware, $what);
}
printf("%d Cisco MPP phone(s)\n", $count);
exit(0);
