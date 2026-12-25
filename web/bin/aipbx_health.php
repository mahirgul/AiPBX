#!/usr/bin/env php
<?php
/**
 * Health checks (Admin → Health checks, docs/health.md).
 *
 *   aipbx_health.php           run the checks that are due, send alarm e-mails and
 *                              the daily summary (cron, every minute, as root)
 *   aipbx_health.php --all     run every check now and print the results; exit 1
 *                              when one fails (aipbx-selftest, CI, after installing)
 *   aipbx_health.php --all --no-mail   the same without sending e-mails
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/helpers.php';
require_once dirname(__DIR__) . '/src/audit_log.php';
require_once dirname(__DIR__) . '/src/services/HealthService.php';
require_once dirname(__DIR__) . '/src/services/AsteriskAclService.php';
require_once dirname(__DIR__) . '/src/sync/SyncPjsipAcl.php';

$args = $_SERVER['argv'] ?? [];
if (in_array('--sync-pjsip-acl', $args, true)) {
    syncPjsipAcl();
    exit(0);
}
$all = in_array('--all', $args, true);
$mail = !in_array('--no-mail', $args, true) && !$all;

$lockPath = '/run/aipbx-health.lock';
if (is_link($lockPath)) {
    fwrite(STDERR, "aipbx-health: refusing symlink lock path\n");
    exit(2);
}
$oldUmask = umask(0077);
$lock = @fopen($lockPath, 'c');
umask($oldUmask);
if (!$lock) {
    exit(0);
}
$lst = @lstat($lockPath);
$fst = @fstat($lock);
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
if (
    $lst === false || $fst === false
    || ($lst['mode'] & 0170000) !== 0100000
    || ($fst['mode'] & 0170000) !== 0100000
    || $fst['dev'] !== $lst['dev'] || $fst['ino'] !== $lst['ino']
    || ($isRoot && (int) $fst['uid'] !== 0)
) {
    fclose($lock);
    fwrite(STDERR, "aipbx-health: unsafe lock file ownership or type\n");
    exit(2);
}
if ($isRoot) {
    @chmod($lockPath, 0600);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fclose($lock);
    exit(0);
}

try {
    $results = HealthService::runDue($all, $mail);
} catch (\Throwable $e) {
    // The database itself may be down: no results to store, but say so.
    fwrite(STDERR, 'aipbx-health: ' . $e->getMessage() . "\n");
    syslog(LOG_ERR, 'aipbx-health: ' . $e->getMessage());
    exit(2);
}

if (!$all) {
    try {
        $aclRes = AsteriskAclService::enforceFailedRegistrationThreshold();
        if (!empty($aclRes['changed'])) {
            if ($isRoot && is_executable('/usr/sbin/runuser')) {
                $cmd = '/usr/sbin/runuser -u www-data -- ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --sync-pjsip-acl';
                $out = [];
                $rc = 1;
                @exec($cmd . ' 2>&1', $out, $rc);
                if ($rc !== 0) {
                    throw new \RuntimeException('www-data syncPjsipAcl failed: ' . implode(' ', $out));
                }
            } else {
                syncPjsipAcl();
            }
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, 'aipbx-health pjsip_acl: ' . $e->getMessage() . "\n");
        syslog(LOG_ERR, 'aipbx-health pjsip_acl: ' . $e->getMessage());
    }
    exit(0);
}
$failed = 0;
foreach ($results as $key => [$status, $message]) {
    printf("%-4s %-18s %s\n", strtoupper($status), $key, $message);
    $failed += $status === 'fail' ? 1 : 0;
}
exit($failed > 0 ? 1 : 0);
