<?php
$state_labels = [
    'running' => t('backup.state_running'),
    'done' => t('backup.state_done'),
    'failed' => t('backup.state_failed'),
];
$state = $status['state'] ?? '';
$js_text = [];
foreach (['creating', 'btn_create', 'upload_choose', 'upload_progress', 'upload_checking', 'upload_failed', 'confirm_delete',
    'kind_uploaded', 'kind_safety', 'btn_download', 'btn_restore', 'btn_delete', 'empty', 'restore_title', 'state_signin',
    'state_running', 'state_done', 'state_failed', 'policy_request_failed', 'kind_encrypted',
    'storage_invalid', 'storage_failed', 'storage_import', 'storage_no_results', 'pull_running', 'pull_success', 'pull_failed',
    'storage_scheme_pq', 'storage_scheme_x25519'] as $k) {
    $js_text[$k] = t('backup.' . $k);
}
$bkTabs = [
    'backups'  => ['label' => t('backup.list_title'), 'icon' => 'fa-box-archive', 'badge' => (string) count($backups)],
    'schedule' => ['label' => t('backup.policy_title'), 'icon' => 'fa-clock'],
    'storage'  => ['label' => t('backup.storage_title'), 'icon' => 'fa-cloud'],
    'status'   => ['label' => t('backup.state_title'), 'icon' => 'fa-terminal'],
];
$activeBkTab = (string) ($_GET['tab'] ?? ($state === 'running' ? 'status' : 'backups'));
if (!isset($bkTabs[$activeBkTab])) {
    $activeBkTab = 'backups';
}
?>
<div class="card">
    <?php echo uiPageHeader('fa-box-archive', t('backup.page_title'), 'backupHelpBox'); ?>
    <?php echo uiTabs($bkTabs, $activeBkTab); ?>

    <?php echo uiHelpBoxOpen('backupHelpBox', t('backup.help_title')); ?>
        <?php echo t('backup.help_body_schedule'); ?>
<?php echo uiHelpBoxClose(); ?>

    <div data-tab-pane="backups"<?php echo $activeBkTab === 'backups' ? '' : ' hidden'; ?>>
        <div class="u-flex-gap u-wrap u-ai-flex-end u-mb-20">
            <button type="button" class="btn btn-primary" id="bk-create" onclick="bkCreate()" <?php echo $creating ? 'disabled' : ''; ?>>
                <i class="fas fa-box-archive"></i> <span id="bk-create-label"><?php echo $creating ? t('backup.creating') : t('backup.btn_create'); ?></span>
            </button>
            <p id="bk-backup-summary" class="u-m-0" aria-live="polite"><?php echo htmlspecialchars($backup_summary); ?></p>
        </div>

        <?php echo uiTableOpen([
            t('backup.col_name'),
            t('backup.col_date'),
            t('backup.col_size'),
            t('backup.col_version'),
            t('backup.col_actions'),
        ], ['body_id' => 'bk-rows', 'search' => false, 'frame' => 'u-mb-24']); ?>
                    <?php foreach ($backups as $b): ?>
                        <tr data-name="<?php echo htmlspecialchars($b['name']); ?>">
                            <td>
                                <code><?php echo htmlspecialchars($b['name']); ?></code>
                                <?php if ($b['encrypted']): ?><span class="badge badge-info"><?php echo t('backup.kind_encrypted'); ?></span><?php endif; ?>
                                <?php if ($b['uploaded']): ?><span class="badge badge-warning"><?php echo t('backup.kind_uploaded'); ?></span><?php endif; ?>
                                <?php if ($b['safety']): ?><span class="badge badge-info"><?php echo t('backup.kind_safety'); ?></span><?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars(formatDateTime($b['time'])); ?></td>
                            <td><?php echo htmlspecialchars(BackupService::humanSize($b['bytes'])); ?></td>
                            <td><?php echo htmlspecialchars($b['version'] !== '' ? 'v' . $b['version'] : '—'); ?></td>
                            <td class="u-flex-gap u-wrap">
                                <button type="button" class="btn btn-secondary btn-sm" data-act="download"><i class="fas fa-download"></i> <?php echo t('backup.btn_download'); ?></button>
                                <button type="button" class="btn btn-warning btn-sm" data-act="restore"><i class="fas fa-rotate-left"></i> <?php echo t('backup.btn_restore'); ?></button>
                                <button type="button" class="btn btn-danger btn-sm" data-act="delete"><i class="fas fa-trash"></i> <?php echo t('backup.btn_delete'); ?></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($backups)): ?>
                        <tr><td colspan="5" class="u-muted"><?php echo t('backup.empty'); ?></td></tr>
                    <?php endif; ?>
                <?php echo uiTableClose(); ?>

        <div id="bk-restore" class="card u-p-16 u-mb-24 u-bd-1-solid-danger" style="display: none;">
            <h4 class="u-fw-700 u-m-0-0-8" id="bk-restore-title"></h4>
            <p class="u-fs-13 u-danger"><i class="fas fa-triangle-exclamation"></i> <?php echo t('backup.restore_warning'); ?></p>
            <div class="form-group">
                <label class="form-label u-fs-12"><?php echo t('backup.restore_scope'); ?></label>
                <label class="u-check-label u-fs-13"><input type="radio" name="bk-scope" value="all" class="u-accent" checked> <?php echo t('backup.restore_all'); ?></label>
                <label class="u-check-label u-fs-13"><input type="radio" name="bk-scope" value="db" class="u-accent"> <?php echo t('backup.restore_db'); ?></label>
            </div>
            <div class="form-group">
                <label class="u-check-label u-fs-13"><input type="checkbox" id="bk-allow-calls" class="u-accent"> <?php echo t('backup.restore_allow_calls'); ?></label>
            </div>
            <div class="form-group">
                <label class="form-label u-fs-12" for="bk-confirm"><?php echo t('backup.restore_type'); ?></label>
                <input type="text" id="bk-confirm" class="form-control" autocomplete="off" spellcheck="false">
            </div>
            <?php if (!$sso_only): ?>
                <div class="form-group">
                    <label class="form-label u-fs-12" for="bk-password"><?php echo t('backup.restore_password'); ?></label>
                    <input type="password" id="bk-password" class="form-control" autocomplete="new-password">
                </div>
            <?php endif; ?>
            <div class="u-flex-gap">
                <button type="button" class="btn btn-danger" id="bk-restore-go" onclick="bkRestoreGo()"><i class="fas fa-rotate-left"></i> <?php echo t('backup.restore_start'); ?></button>
                <button type="button" class="btn btn-secondary" onclick="bkRestoreClose()"><?php echo t('backup.restore_cancel'); ?></button>
            </div>
        </div>

        <h4 class="u-fw-700 u-m-0-0-8"><?php echo t('backup.upload_title'); ?></h4>
        <p class="u-muted u-fs-12 u-m-0-0-12"><?php echo t('backup.upload_help'); ?></p>
        <div class="u-flex-gap u-wrap u-ai-center">
            <input type="file" id="bk-file" accept=".gz,.tgz,.age,application/gzip">
            <label for="bk-upload-key"><?php echo t('backup.storage_upload_key'); ?></label>
            <input type="password" id="bk-upload-key" autocomplete="new-password" class="form-control u-w-100-2">
            <button type="button" class="btn btn-secondary" id="bk-upload" onclick="bkUpload()"><i class="fas fa-upload"></i> <?php echo t('backup.btn_upload'); ?></button>
            <span class="u-fs-12 u-muted" id="bk-upload-state"></span>
        </div>
    </div>

    <div data-tab-pane="schedule"<?php echo $activeBkTab === 'schedule' ? '' : ' hidden'; ?>>
        <form id="bk-policy" class="u-flex-gap u-wrap u-ai-flex-end u-mb-20">
            <div class="form-group u-m-0">
                <label class="form-label" for="bk-frequency"><?php echo t('backup.frequency'); ?></label>
                <select class="form-control" id="bk-frequency" name="frequency">
                    <?php foreach (['daily', 'weekly', 'monthly', 'disabled'] as $frequency): ?>
                        <option value="<?php echo $frequency; ?>" <?php echo $policy['frequency'] === $frequency ? 'selected' : ''; ?>><?php echo t('backup.frequency_' . $frequency); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group u-m-0">
                <label class="form-label" for="bk-time"><?php echo t('backup.schedule_time'); ?></label>
                <input type="time" id="bk-time" class="form-control" required value="<?php echo sprintf('%02d:%02d', $policy['hour'], $policy['minute']); ?>">
            </div>
            <div class="form-group u-m-0" id="bk-weekday-group" <?php echo $policy['frequency'] !== 'weekly' ? 'hidden' : ''; ?>>
                <label class="form-label" for="bk-weekday"><?php echo t('backup.weekday'); ?></label>
                <select class="form-control" id="bk-weekday" name="weekday">
                    <?php foreach (['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as $number => $day): ?>
                        <option value="<?php echo $number; ?>" <?php echo $policy['weekday'] === $number ? 'selected' : ''; ?>><?php echo t('backup.day_' . $day); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php foreach (['monthday' => [1, 28, 'monthday'], 'days' => [1, 999, 'keep_days'], 'count' => [0, 365, 'keep_count']] as $field => [$min, $max, $key]): ?>
                <div class="form-group u-m-0"<?php if ($field === 'monthday'): ?> id="bk-monthday-group" <?php echo $policy['frequency'] !== 'monthly' ? 'hidden' : ''; ?><?php endif; ?>>
                    <label class="form-label" for="bk-<?php echo $field; ?>"><?php echo t('backup.' . $key); ?></label>
                    <input type="number" id="bk-<?php echo $field; ?>" name="<?php echo $field; ?>" class="form-control u-w-100-2" min="<?php echo $min; ?>" max="<?php echo $max; ?>" value="<?php echo $policy[$field]; ?>" required>
                </div>
            <?php endforeach; ?>
            <?php echo uiSaveButton(); ?>
        </form>
        <p class="u-muted u-fs-12"><?php echo t('backup.policy_help'); ?></p>
    </div>

    <div data-tab-pane="storage"<?php echo $activeBkTab === 'storage' ? '' : ' hidden'; ?>>
        <?php
            $bkKeyType = (string) ($storage['key_type'] ?? 'none');
            $bkAgePq = !empty($storage['pq_supported']);
            $bkAgeVer = (string) ($storage['age_version'] ?? '');
        ?>
        <div class="u-flex-gap u-wrap u-ai-center u-mb-10">
            <?php echo uiHint(t('backup.storage_help')); ?>
            <?php if ($bkKeyType === 'pq'): ?>
                <span class="badge badge-success"><?php echo t('backup.storage_scheme_label'); ?>: <?php echo t('backup.storage_scheme_pq'); ?></span>
            <?php elseif ($bkKeyType === 'x25519'): ?>
                <span class="badge badge-info"><?php echo t('backup.storage_scheme_label'); ?>: <?php echo t('backup.storage_scheme_x25519'); ?></span>
            <?php else: ?>
                <span class="badge badge-secondary"><?php echo t('backup.storage_scheme_label'); ?>: <?php echo t('backup.storage_scheme_none'); ?></span>
            <?php endif; ?>
            <span class="badge <?php echo $bkAgePq ? 'badge-success' : 'badge-secondary'; ?>">
                <?php echo $bkAgePq ? t('backup.storage_age_pq_ready') : t('backup.storage_age_pq_unavailable'); ?>
                <?php if ($bkAgeVer !== ''): ?>(<?php echo htmlspecialchars($bkAgeVer); ?>)<?php endif; ?>
            </span>
        </div>
        <form id="bk-storage-form" class="u-flex-gap u-wrap u-ai-flex-end u-mb-20">
            <?php foreach (['type' => ['none', 's3', 'sftp', 'ftp', 'ftps', 'nfs'], 'mode' => ['archive', 'restic']] as $control => $options): ?>
                <div class="form-group u-m-0">
                    <label class="form-label" for="bk-storage-<?php echo $control; ?>"><?php echo t('backup.storage_' . $control); ?></label>
                    <select class="form-control" id="bk-storage-<?php echo $control; ?>" name="<?php echo $control; ?>">
                        <?php foreach ($options as $option): ?>
                            <option value="<?php echo $option; ?>" <?php echo ($storage[$control] ?? $options[0]) === $option ? 'selected' : ''; ?>><?php echo t('backup.storage_' . $option); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endforeach; ?>
            <?php foreach (['encrypted' => '', 'recordings' => 'restic', 'path_style' => 's3'] as $option => $requires): ?>
                <label class="u-check-label" data-storage-show="<?php echo $requires; ?>">
                    <input type="checkbox" class="u-accent" id="bk-storage-<?php echo $option; ?>" name="<?php echo $option; ?>" value="1" <?php echo !empty($storage[$option]) ? 'checked' : ''; ?>>
                    <?php echo t('backup.storage_' . $option); ?>
                </label>
            <?php endforeach; ?>
            <?php foreach ([
                'host' => ['text','sftp ftp ftps nfs'], 'port' => ['number','sftp ftp ftps'],
                'endpoint' => ['url','s3'], 'region' => ['text','s3'], 'bucket' => ['text','s3'],
                'export' => ['text','nfs'], 'path' => ['text','remote'],
                'user' => ['text','s3 sftp ftp ftps'], 'secret' => ['password','s3 sftp ftp ftps'],
                'remote_keep' => ['number','remote'], 'identity' => ['password','encrypted'],
                'restic_password' => ['password','restic'], 'known_hosts' => ['textarea','sftp'],
                'ssh_key' => ['textarea','sftp'],
            ] as $field => [$inputType, $requires]): ?>
                <div class="form-group u-m-0" data-storage-show="<?php echo $requires; ?>" hidden>
                    <label class="form-label" for="bk-storage-<?php echo $field; ?>"><?php echo t('backup.storage_' . $field); ?></label>
                    <?php if ($inputType === 'textarea'): ?>
                        <textarea class="form-control" rows="2" id="bk-storage-<?php echo $field; ?>" name="<?php echo $field; ?>" autocomplete="off"><?php echo $field === 'known_hosts' ? htmlspecialchars((string) ($storage[$field] ?? '')) : ''; ?></textarea>
                    <?php else: ?>
                        <input type="<?php echo $inputType; ?>" class="form-control" id="bk-storage-<?php echo $field; ?>" name="<?php echo $field; ?>" autocomplete="off"
                            value="<?php echo $inputType === 'password' ? '' : htmlspecialchars((string) ($storage[$field] ?? ($field === 'remote_keep' ? 14 : ''))); ?>">
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php echo uiSaveButton(); ?>
            <button type="button" class="btn btn-secondary btn-sm" id="bk-storage-keygen" data-storage-show="encrypted" hidden>
                <i class="fas fa-key"></i> <?php echo t('backup.storage_keygen'); ?>
            </button>
        </form>
        <div id="bk-keygen-output" class="alert alert-warning u-mb-10 u-fs-12" hidden>
            <i class="fas fa-key"></i>
            <div>
                <div class="u-fw-600 u-mb-4"><?php echo t('backup.storage_keygen_title'); ?> (<span id="bk-keygen-scheme"></span>)</div>
                <div><?php echo t('backup.storage_keygen_secret'); ?>: <code id="bk-keygen-secret" class="u-user-select-all"></code></div>
                <div><?php echo t('backup.storage_keygen_recipient'); ?>: <code id="bk-keygen-recipient" class="u-user-select-all"></code></div>
                <div class="u-muted u-mt-4"><?php echo t('backup.storage_keygen_save_hint'); ?></div>
            </div>
        </div>
        <div class="u-flex-gap u-wrap">
            <button type="button" class="btn btn-secondary btn-sm" data-backup-storage-action="storage-test"><i class="fas fa-vial" aria-hidden="true"></i> <?php echo t('backup.storage_test'); ?></button>
            <button type="button" class="btn btn-secondary btn-sm" data-backup-storage-action="remote-list"><i class="fas fa-box-archive" aria-hidden="true"></i> <?php echo t('backup.storage_remote_list'); ?></button>
            <button type="button" class="btn btn-secondary btn-sm" data-backup-storage-action="snapshot-list"><i class="fas fa-camera" aria-hidden="true"></i> <?php echo t('backup.storage_snapshot_list'); ?></button>
        </div>
        <div id="bk-storage-results" class="u-mb-10"></div>
        <div id="bk-pull-state" role="status" class="u-fs-13"><?php echo $pull['state'] !== '' ? htmlspecialchars(trim(t('backup.pull_' . $pull['state']) . ' ' . $pull['name'])) : ''; ?></div>
    </div>

    <div data-tab-pane="status"<?php echo $activeBkTab === 'status' ? '' : ' hidden'; ?>>
        <div class="u-fs-13 u-mb-12" id="bk-state">
            <?php if ($state !== ''): ?>
                <strong><?php echo htmlspecialchars($state_labels[$state] ?? $state); ?></strong> — <?php echo htmlspecialchars((string) ($status['step'] ?? '')); ?>
            <?php else: ?>—<?php endif; ?>
        </div>
        <div class="u-strong u-fs-12 u-mb-6"><?php echo t('backup.log_title'); ?></div>
        <pre class="u-maxh-280 u-of-auto u-fs-12 u-p-12 u-r-8 u-bd-1-solid-border-color u-bg-bg-sidebar" id="bk-log"><?php echo htmlspecialchars($log_tail ?: '—'); ?></pre>
    </div>
</div>

<script>
window.BACKUP_PAGE = {
    running: <?php echo json_encode($state === 'running'); ?>,
    creating: <?php echo json_encode((bool) $creating); ?>,
    pulling: <?php echo json_encode($pull['state'] === 'running'); ?>,
    ssoOnly: <?php echo json_encode((bool) $sso_only); ?>,
    text: <?php echo json_encode($js_text, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>
};
</script>
<script src="<?php echo asset('/assets/js/backup.js'); ?>"></script>
