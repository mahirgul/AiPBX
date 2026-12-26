<?php

declare(strict_types=1);

/**
 * DSS/BLF key layout validation/storage and TFTP/FTP file export helper
 * for PhoneProvisionService.
 */
final class PhoneKeyAndTftpHelper
{
    public static function getKeys(int $userId): array
    {
        $stmt = getDB()->prepare('SELECT page, position, key_type AS type, target, label FROM pbx_phone_keys WHERE user_id = ? ORDER BY page, position');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param callable(int): ?array $userRowFn
     */
    public static function saveKeys(int $userId, array $keys, string $csrf, callable $userRowFn): array
    {
        return PBXHelper::handleAction($csrf, function () use ($userId, $keys, $userRowFn) {
            $user = $userRowFn($userId);
            if ($user === null) {
                throw new \Exception(t('phones.err_user'));
            }
            $rows = self::validateKeys($keys);
            self::writeKeys($userId, $rows);
            writeAuditLog('phones', 'key_layout', $userId, (string) $user['extension'], 'update', $_SESSION['user_id'] ?? null);
            PhoneProvisionService::exportTftpQuietly();
            return t('phones.keys_saved');
        });
    }

    /**
     * @param callable(int): ?array $userRowFn
     */
    public static function copyKeys(int $fromUser, array $toUsers, string $csrf, callable $userRowFn): array
    {
        return PBXHelper::handleAction($csrf, function () use ($fromUser, $toUsers, $userRowFn) {
            $rows = self::getKeys($fromUser);
            $n = 0;
            foreach (array_unique(array_map('intval', $toUsers)) as $to) {
                $targetUser = $userRowFn($to);
                if ($to === $fromUser || $targetUser === null) {
                    continue;
                }
                self::writeKeys($to, $rows);
                writeAuditLog('phones', 'key_layout', $to, (string) $targetUser['extension'], 'copy', $_SESSION['user_id'] ?? null);
                $n++;
            }
            if ($n === 0) {
                throw new \Exception(t('phones.err_copy_none'));
            }
            PhoneProvisionService::exportTftpQuietly();
            return sprintf(t('phones.keys_copied'), $n);
        });
    }

    /** @return list<array{page: int, position: int, type: string, target: string, label: string}> */
    public static function validateKeys(array $keys): array
    {
        $rows = [];
        $seen = [];
        foreach ($keys as $k) {
            $type = (string) ($k['type'] ?? '');
            if ($type === '') {
                continue;
            }
            if (!in_array($type, PhoneProvisionService::KEY_TYPES, true)) {
                throw new \Exception(t('phones.err_key_type'));
            }
            $page = (int) ($k['page'] ?? 0);
            $pos = (int) ($k['position'] ?? 0);
            if ($page < 0 || $page > 6 || $pos < 1 || $pos > 160) {
                throw new \Exception(t('phones.err_key_position'));
            }
            $target = trim((string) ($k['target'] ?? ''));
            if (in_array($type, ['blf', 'speeddial', 'park'], true)) {
                if (!preg_match('/^[0-9*#+]{1,32}$/', $target)) {
                    throw new \Exception(sprintf(t('phones.err_key_target'), $pos));
                }
            } elseif ($type === 'line' && preg_match('/^[0-9]{1,20}$/D', $target)) {
                // Only a device-only extension: another person's number would register as them.
                if (PhoneProvisionService::deviceExtension($target) === null) {
                    throw new \Exception(sprintf(t('phones.err_key_line_target'), $pos));
                }
            } else {
                $target = '';
            }
            $label = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($k['label'] ?? ''))), 0, 64);
            if (isset($seen["{$page}-{$pos}"])) {
                continue;
            }
            $seen["{$page}-{$pos}"] = true;
            $rows[] = ['page' => $page, 'position' => $pos, 'type' => $type, 'target' => $target, 'label' => $label];
        }
        return $rows;
    }

    private static function writeKeys(int $userId, array $rows): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM pbx_phone_keys WHERE user_id = ?')->execute([$userId]);
            $ins = $db->prepare('INSERT INTO pbx_phone_keys (user_id, page, position, key_type, target, label) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($rows as $r) {
                $ins->execute([$userId, (int) $r['page'], (int) $r['position'], $r['type'], $r['target'], $r['label']]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * @param callable(int): ?array $userRowFn
     * @return array{written: int, removed: int, files: int}
     */
    public static function exportTftp(?string $dir, callable $userRowFn): array
    {
        $dir = $dir ?? (getenv('AIPBX_TFTP_DIR') ?: '/var/lib/aipbx/tftp');
        $db = getDB();
        $lockName = 'aipbx_tftp_export';
        $locked = false;
        try {
            $lockStmt = $db->prepare('SELECT GET_LOCK(?, 10)');
            $lockStmt->execute([$lockName]);
            $locked = ((int) $lockStmt->fetchColumn()) === 1;
        } catch (\Throwable $e) {
            $locked = false;
        }
        try {
            $old = json_decode((string) getSystemSetting('provision_tftp_files', '[]'), true);
            $old = is_array($old) ? array_values(array_filter($old, 'is_string')) : [];
            $exportEnabled = getSystemSetting('provision_tftp_export', '0') === '1';
            $dirOk = is_dir($dir) && !is_link($dir) && is_writable($dir);

            // Never wipe the tracked file list if the folder is temporarily missing/unwritable or symlinked.
            if ($exportEnabled && !$dirOk) {
                return ['written' => 0, 'removed' => 0, 'files' => count(array_unique($old))];
            }

            $new = [];
            $written = 0;
            // One file into the folder, atomically, never through a link; unchanged files are left alone.
            $write = static function (string $name, string $body) use ($dir, &$new, &$written): void {
                if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,119}$/D', $name) || str_contains($name, '..')) {
                    return;
                }
                $new[] = $name;
                $path = $dir . '/' . $name;
                if (is_link($path) || (is_file($path) && @file_get_contents($path) === $body)) {
                    return;
                }
                $tmp = $dir . '/.' . $name . '.' . bin2hex(random_bytes(8)) . '.tmp';
                $fh = @fopen($tmp, 'xb');
                if ($fh === false) {
                    return;
                }
                $bytes = @fwrite($fh, $body);
                @fclose($fh);
                if ($bytes === strlen($body) && @chmod($tmp, 0644)) {
                    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                        @chown($tmp, 'www-data');
                        @chgrp($tmp, 'www-data');
                    }
                    if (@rename($tmp, $path)) {
                        $written++;
                        return;
                    }
                }
                @unlink($tmp);
            };
            if ($exportEnabled) {
                $phones = $db->query('SELECT * FROM pbx_phones WHERE user_id IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
                foreach ($phones as $phone) {
                    $tpl = PhoneTemplates::forModel((string) $phone['model']);
                    $user = $userRowFn((int) $phone['user_id']);
                    if ($tpl === null || $user === null || (int) $user['is_active'] !== 1) {
                        continue;
                    }
                    $ctx = PhoneProvisionService::withConfigVersion($phone, $tpl, PhoneProvisionService::buildContext($phone, $user), true);
                    foreach ($tpl->exportFiles((string) $phone['mac'], (string) $phone['model']) as $name) {
                        $write($name, $tpl->renderFile($name, $ctx));
                    }
                }
                // Files without secrets that phones fresh from the box ask for by a vendor
                // default name (Cisco MPP over TFTP: <model>-3PCC.xml, pointing at its own file).
                foreach (PhoneTemplates::all() as $tpl) {
                    foreach ($tpl->staticExportFiles(PhoneProvisionService::baseUrl()) as $name => $body) {
                        $write((string) $name, (string) $body);
                    }
                }
            }

            $removed = 0;
            $keptFailed = [];
            if ($dirOk) {
                foreach (array_diff($old, $new) as $name) {
                    if (
                        preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,119}$/D', $name)
                        && !str_contains($name, '..')
                    ) {
                        $oldPath = $dir . '/' . $name;
                        if (is_link($oldPath)) {
                            $keptFailed[] = $name;
                        } elseif (file_exists($oldPath)) {
                            if (@unlink($oldPath)) {
                                $removed++;
                            } else {
                                $keptFailed[] = $name;
                            }
                        }
                    }
                }
            } else {
                // Export disabled while folder is unavailable: keep stale tracking so cleanup runs once writable.
                $keptFailed = array_values(array_diff($old, $new));
            }

            $persisted = array_values(array_unique(array_merge($new, $keptFailed)));
            if ($old !== $persisted) {
                $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                    ->execute(['provision_tftp_files', (string) json_encode($persisted)]);
                resetSystemSettingsCache();
            }
            return ['written' => $written, 'removed' => $removed, 'files' => count(array_unique($new))];
        } finally {
            if ($locked) {
                try {
                    $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
                } catch (\Throwable $e) {
                }
            }
        }
    }

    /**
     * @param list<string> $passwords
     * @return list<string>
     */
    public static function secretForms(array $passwords): array
    {
        $forms = [];
        foreach ($passwords as $p) {
            $p = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $p));
            if (strlen($p) < 4) {
                continue;
            }
            foreach ([$p, mb_substr($p, 0, 128), mb_substr($p, 0, 31)] as $v) {
                $forms[] = $v;
                $forms[] = htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            }
        }
        $forms = array_values(array_unique($forms));
        usort($forms, fn($a, $b) => strlen($b) <=> strlen($a));
        return $forms;
    }
}
