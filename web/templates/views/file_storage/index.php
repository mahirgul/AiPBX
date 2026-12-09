<?php
/** @var string $csrf @var array $settings @var string $maskedSecret @var array $maskedSftpSecrets @var bool $sftpConfigured @var array $status */
$backend = $settings['storage_backend'];
$inUse = $status['backend'] ?? '';
$migration = $status['migration'] ?? [];
$localFiles = (int) ($status['local_files'] ?? 0);
$recStorage = $settings['recordings_storage'] ?? 'local';
$faxStorage = $settings['faxes_storage'] ?? 'local';
$vmTarget = $settings['voicemail_archive_target'] ?? 's3';
?>
<div class="card">
    <?php echo uiPageHeaderOpen('fa-hard-drive', t('storage.header_title'), 'storageHelpBox'); ?>
<?php if (empty($status['reachable'])): ?>
                <span class="badge badge-warning u-ml-8 u-fs-11"><?php echo t('storage.chat_unreachable'); ?></span>
            <?php else: ?>
                <span class="badge badge-success u-ml-8 u-fs-11"><?php echo t('storage.in_use_' . ($inUse === 's3' ? 's3' : 'local')); ?></span>
            <?php endif; ?>
<?php echo uiPageHeaderActions(); ?>

<?php echo uiPageHeaderClose(); ?>

    <?php echo uiHelpBoxOpen('storageHelpBox', t('storage.help_title')); ?>
        <?php echo t('storage.help_body'); ?>
<?php echo uiHelpBoxClose(); ?>

    <form method="POST" autocomplete="off" class="u-card-pad" id="storageForm">
        <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">

        <div class="form-group">
            <label class="form-label"><?php echo t('storage.backend'); ?></label>
            <?php foreach (FileStorageService::BACKENDS as $b): ?>
                <label class="u-check-label-6 u-mb-4" style="display: block;">
                    <input type="radio" name="storage_backend" value="<?php echo $b; ?>" class="u-accent storage-backend" <?php echo $backend === $b ? 'checked' : ''; ?>>
                    <strong><?php echo t('storage.backend_' . $b); ?></strong>
                    <span class="u-muted u-fs-12">· <?php echo t('storage.backend_' . $b . '_desc'); ?></span>
                </label>
            <?php endforeach; ?>
        </div>

        <div class="storage-s3">
            <div class="u-grid-2">
                <div class="form-group">
                    <label class="form-label"><?php echo t('storage.endpoint'); ?></label>
                    <input type="text" name="storage_s3_endpoint" class="form-control" value="<?php echo h($settings['storage_s3_endpoint']); ?>" placeholder="https://minio.example.com:9000">
                    <small class="u-hint u-fs-11"><?php echo t('storage.endpoint_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('storage.region'); ?></label>
                    <input type="text" name="storage_s3_region" class="form-control" value="<?php echo h($settings['storage_s3_region']); ?>" placeholder="us-east-1">
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('storage.bucket'); ?></label>
                    <input type="text" name="storage_s3_bucket" class="form-control" value="<?php echo h($settings['storage_s3_bucket']); ?>" placeholder="aipbx-chat">
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('storage.prefix'); ?></label>
                    <input type="text" name="storage_s3_prefix" class="form-control" value="<?php echo h($settings['storage_s3_prefix']); ?>" placeholder="pbx1">
                    <small class="u-hint u-fs-11"><?php echo t('storage.prefix_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('storage.access_key'); ?></label>
                    <input type="text" name="storage_s3_access_key" class="form-control" value="<?php echo h($settings['storage_s3_access_key']); ?>" autocomplete="off">
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('storage.secret_key'); ?></label>
                    <input type="password" name="storage_s3_secret_key" class="form-control" value="" autocomplete="new-password"
                           placeholder="<?php echo h($maskedSecret !== '' ? $maskedSecret . ' · ' . t('storage.secret_keep') : ''); ?>">
                </div>
            </div>
            <label class="u-check-label-6" style="display: block;">
                <input type="checkbox" name="storage_s3_path_style" value="1" class="u-accent" <?php echo $settings['storage_s3_path_style'] === '1' ? 'checked' : ''; ?>>
                <?php echo t('storage.path_style'); ?>
            </label>
            <label class="u-check-label-6 u-mt-8" style="display: block;">
                <input type="checkbox" name="recordings_storage" value="s3" class="u-accent" <?php echo ($settings['recordings_storage'] ?? 'local') === 's3' ? 'checked' : ''; ?>>
                <strong><?php echo t('storage.recordings'); ?></strong>
                <span class="u-muted u-fs-12">· <?php echo t('storage.recordings_help'); ?></span>
            </label>
            <label class="u-check-label-6 u-mt-4" style="display: block;">
                <input type="checkbox" name="faxes_storage" value="s3" class="u-accent" <?php echo ($settings['faxes_storage'] ?? 'local') === 's3' ? 'checked' : ''; ?>>
                <strong><?php echo t('storage.faxes'); ?></strong>
                <span class="u-muted u-fs-12">· <?php echo t('storage.faxes_help'); ?></span>
            </label>
            <div class="form-group u-mt-8 u-maxw-420">
                <label class="form-label"><?php echo t('storage.voicemail_days'); ?></label>
                <input type="number" min="0" max="3650" name="voicemail_archive_days" class="form-control" value="<?php echo (int) ($settings['voicemail_archive_days'] ?? 0); ?>">
                <small class="u-hint u-fs-11"><?php echo t('storage.voicemail_days_help'); ?></small>
            </div>
        </div>

        <div class="u-d-flex u-gap-8 u-mt-12 u-wrap">
            <button type="submit" name="save_storage" value="1" class="btn btn-primary"><i class="fas fa-check"></i> <?php echo t('storage.save'); ?></button>
            <button type="submit" name="test_storage" value="1" class="btn btn-secondary storage-s3"><i class="fas fa-plug-circle-check"></i> <?php echo t('storage.test'); ?></button>
        </div>
    </form>
</div>

<?php if (!empty($status['reachable']) && ($inUse === 's3' || !empty($migration['started']))): ?>
<div class="card u-mt-16">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-cloud-arrow-up u-primary"></i> <?php echo t('storage.migrate_title'); ?></div>
    </div>
    <div class="u-card-pad">
        <p><?php echo sprintf(t('storage.local_files'), $localFiles); ?></p>
        <?php if (!empty($migration['started'])): ?>
            <p class="u-muted u-fs-12">
                <?php echo !empty($migration['running'])
                    ? sprintf(t('storage.migrate_running'), (int) $migration['moved'], (int) $migration['total'])
                    : sprintf(t('storage.migrate_done'), (int) $migration['moved'], (int) $migration['failed']); ?>
                <?php if (!empty($migration['last_error'])): ?>
                    <br><?php echo h(t('storage.migrate_last_error') . ' ' . $migration['last_error']); ?>
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <?php if ($inUse === 's3' && $localFiles > 0 && empty($migration['running'])): ?>
            <form method="POST" class="u-m-0">
                <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
                <button type="submit" name="migrate_storage" value="1" class="btn btn-secondary"><i class="fas fa-truck-moving"></i> <?php echo t('storage.migrate'); ?></button>
            </form>
            <small class="u-hint u-fs-11"><?php echo t('storage.migrate_help'); ?></small>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="card u-mt-16">
    <div class="card-header">
        <div class="card-title">
            <i class="fas fa-server u-primary"></i> <?php echo t('storage.sftp_title'); ?>
            <?php if (!empty($sftpConfigured)): ?>
                <span class="badge badge-success u-ml-8 u-fs-11"><?php echo t('storage.sftp_configured'); ?></span>
            <?php else: ?>
                <span class="badge badge-secondary u-ml-8 u-fs-11"><?php echo t('storage.sftp_not_configured'); ?></span>
            <?php endif; ?>
        </div>
    </div>
    <form method="POST" autocomplete="off" class="u-card-pad" id="sftpArchiveForm">
        <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
        <p class="u-muted u-fs-12 u-mb-12"><?php echo t('storage.sftp_help'); ?></p>

        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.sftp_host'); ?></label>
                <input type="text" name="archive_sftp_host" class="form-control" value="<?php echo h($settings['archive_sftp_host'] ?? ''); ?>" placeholder="archive.example.com">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.sftp_port'); ?></label>
                <input type="number" min="1" max="65535" name="archive_sftp_port" class="form-control" value="<?php echo (int) ($settings['archive_sftp_port'] ?? 22); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.sftp_user'); ?></label>
                <input type="text" name="archive_sftp_user" class="form-control" value="<?php echo h($settings['archive_sftp_user'] ?? ''); ?>" placeholder="pbx-archive" autocomplete="off">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.sftp_base_path'); ?></label>
                <input type="text" name="archive_sftp_base_path" class="form-control" value="<?php echo h($settings['archive_sftp_base_path'] ?? ''); ?>" placeholder="aipbx-archive">
                <small class="u-hint u-fs-11"><?php echo t('storage.sftp_base_path_help'); ?></small>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.sftp_password'); ?></label>
                <input type="password" name="archive_sftp_password" id="archiveSftpPassword" class="form-control" value="" autocomplete="new-password"
                       placeholder="<?php echo h(($maskedSftpSecrets['password'] ?? '') !== '' ? $maskedSftpSecrets['password'] . ' · ' . t('storage.secret_keep') : ''); ?>">
                <label class="u-check-label-6 u-mt-4" style="display: block;">
                    <input type="checkbox" name="sftp_clear_password" id="sftpClearPassword" value="1" class="u-accent">
                    <span class="u-fs-11 u-muted"><?php echo t('storage.sftp_clear_password'); ?></span>
                </label>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.sftp_retries'); ?></label>
                <input type="number" min="1" max="5" name="archive_sftp_retries" class="form-control" value="<?php echo (int) ($settings['archive_sftp_retries'] ?? 3); ?>">
                <small class="u-hint u-fs-11"><?php echo t('storage.sftp_retries_help'); ?></small>
            </div>
        </div>

        <div class="form-group">
            <label class="form-label"><?php echo t('storage.sftp_key'); ?></label>
            <textarea name="archive_sftp_key" id="archiveSftpKey" rows="4" class="form-control"
                      placeholder="<?php echo h(!empty($maskedSftpSecrets['key_configured']) ? t('storage.sftp_key_keep') : '-----BEGIN OPENSSH PRIVATE KEY-----'); ?>"></textarea>
            <label class="u-check-label-6 u-mt-4" style="display: block;">
                <input type="checkbox" name="sftp_clear_key" id="sftpClearKey" value="1" class="u-accent">
                <span class="u-fs-11 u-muted"><?php echo t('storage.sftp_clear_key'); ?></span>
            </label>
        </div>

        <div class="form-group">
            <label class="form-label"><?php echo t('storage.sftp_known_hosts'); ?></label>
            <textarea name="archive_sftp_known_hosts" rows="3" class="form-control"
                      placeholder="archive.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI..."><?php echo h($settings['archive_sftp_known_hosts'] ?? ''); ?></textarea>
            <small class="u-hint u-fs-11"><?php echo t('storage.sftp_known_hosts_help'); ?></small>
        </div>

        <div class="u-grid-2 u-mt-12">
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.recordings_target'); ?></label>
                <select name="recordings_storage" class="form-control">
                    <option value="local" <?php echo $recStorage === 'local' ? 'selected' : ''; ?>><?php echo t('storage.target_local'); ?></option>
                    <option value="s3" <?php echo $recStorage === 's3' ? 'selected' : ''; ?>><?php echo t('storage.target_s3'); ?></option>
                    <option value="sftp" <?php echo $recStorage === 'sftp' ? 'selected' : ''; ?>><?php echo t('storage.target_sftp'); ?></option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.faxes_target'); ?></label>
                <select name="faxes_storage" class="form-control">
                    <option value="local" <?php echo $faxStorage === 'local' ? 'selected' : ''; ?>><?php echo t('storage.target_local'); ?></option>
                    <option value="s3" <?php echo $faxStorage === 's3' ? 'selected' : ''; ?>><?php echo t('storage.target_s3'); ?></option>
                    <option value="sftp" <?php echo $faxStorage === 'sftp' ? 'selected' : ''; ?>><?php echo t('storage.target_sftp'); ?></option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.voicemail_target'); ?></label>
                <select name="voicemail_archive_target" class="form-control">
                    <option value="s3" <?php echo $vmTarget === 's3' ? 'selected' : ''; ?>><?php echo t('storage.target_s3'); ?></option>
                    <option value="sftp" <?php echo $vmTarget === 'sftp' ? 'selected' : ''; ?>><?php echo t('storage.target_sftp'); ?></option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('storage.voicemail_days'); ?></label>
                <input type="number" min="0" max="3650" name="voicemail_archive_days" class="form-control" value="<?php echo (int) ($settings['voicemail_archive_days'] ?? 0); ?>">
                <small class="u-hint u-fs-11"><?php echo t('storage.voicemail_days_help'); ?></small>
            </div>
        </div>

        <div class="u-d-flex u-gap-8 u-mt-12 u-wrap">
            <button type="submit" name="save_sftp_storage" value="1" class="btn btn-primary"><i class="fas fa-check"></i> <?php echo t('storage.sftp_save'); ?></button>
            <button type="submit" name="test_sftp_storage" value="1" class="btn btn-secondary"><i class="fas fa-plug-circle-check"></i> <?php echo t('storage.sftp_test'); ?></button>
        </div>
    </form>
</div>

<script src="<?php echo asset('/assets/js/file_storage.js'); ?>"></script>
