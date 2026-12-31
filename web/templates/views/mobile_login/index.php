<?php /* Layout: templates/layouts/auth_header.php — BaseController::renderAuthPage() */ ?>
    <style>
        .ml-section { border: 1px solid var(--border-color); border-radius: 12px; padding: 18px; margin-bottom: 16px; }
        .ml-section h3 { font-size: 15px; font-weight: 700; margin: 0 0 12px 0; display: flex; align-items: center; gap: 8px; }
        .ml-steps { margin: 0; padding-left: 20px; font-size: 13px; color: var(--text-muted); line-height: 1.7; }
        .ml-qr { background: #fff; border-radius: 10px; padding: 10px; width: 100%; max-width: 240px; margin: 0 auto 14px auto; display: block; }
        .ml-note { font-size: 12px; color: var(--text-muted); text-align: center; margin-top: 8px; }
        .ml-open { width: 100%; justify-content: center; padding: 16px; font-size: 16px; }
    </style>
    <div class="auth-card u-maxw-460">
        <div class="u-ta-center u-mb-22">
            <div class="brand-icon u-w-56 u-h-56 u-m-0-auto-16-auto u-fs-24">
                <i class="fas fa-mobile-alt u-primary"></i>
            </div>
            <h2 class="u-fs-22 u-fw-800"><?php echo htmlspecialchars($brand_title); ?></h2>
            <p class="u-muted u-fs-13 u-mt-6"><?php echo t('mobile_login.page_title'); ?></p>
        </div>

        <?php if (!$info['valid']): ?>
            <div class="u-bg-rgba-239-68-68-0-15 u-bd-1-solid-danger u-danger u-p-16-16 u-r-12 u-fs-13 u-mb-20 u-ta-center">
                <i class="fas fa-exclamation-circle"></i>
                <?php echo t('mobile_login.error_' . ($info['reason'] ?? 'invalid')); ?>
            </div>
            <p class="u-fs-13 u-muted u-text-center u-mb-18"><?php echo t('mobile_login.error_hint'); ?></p>
            <a href="/login" class="btn btn-primary u-w-100 u-jc-center u-p-14">
                <i class="fas fa-sign-in-alt"></i> <?php echo t('mobile_login.web_login'); ?>
            </a>
        <?php else: ?>
            <p class="u-fs-14 u-text-center u-mb-18">
                <?php echo t('mobile_login.greeting'); ?>
                <strong><?php echo htmlspecialchars($info['user']['full_name'] ?: $info['user']['username']); ?></strong>
                (<?php echo t('mobile_login.extension'); ?> <?php echo htmlspecialchars($info['user']['extension']); ?>)
            </p>

            <?php
            $openSection = function () use ($platform, $android_link, $app_link, $play_url, $ios_url) { ?>
                <div class="ml-section">
                    <h3><i class="fas fa-mobile-alt u-primary"></i> <?php echo t('mobile_login.phone_title'); ?></h3>
                    <a href="<?php echo htmlspecialchars($platform === 'ios' ? $app_link : $android_link); ?>" class="btn btn-primary ml-open">
                        <i class="fas fa-external-link-alt"></i> <?php echo t('mobile_login.open_app'); ?>
                    </a>
                    <p class="ml-note">
                        <?php if ($platform === 'ios'): ?>
                            <?php echo t('mobile_login.install_ios'); ?>
                            <a href="<?php echo htmlspecialchars($ios_url); ?>" rel="noreferrer" target="_blank">App Store</a>
                        <?php else: ?>
                            <?php echo t('mobile_login.install_android'); ?>
                            <a href="<?php echo htmlspecialchars($play_url); ?>" rel="noreferrer" target="_blank">Google Play</a>
                        <?php endif; ?>
                    </p>
                </div>
            <?php };

            $qrSection = function () use ($qr, $play_url, $ios_url) { ?>
                <div class="ml-section">
                    <h3><i class="fas fa-qrcode u-primary"></i> <?php echo t('mobile_login.qr_title'); ?></h3>
                    <?php if ($qr !== ''): ?>
                        <img class="ml-qr" src="<?php echo htmlspecialchars($qr); ?>" alt="QR">
                    <?php endif; ?>
                    <ol class="ml-steps">
                        <li><?php echo t('mobile_login.qr_step1'); ?> (<a href="<?php echo htmlspecialchars($ios_url); ?>" rel="noreferrer" target="_blank">App Store</a> / <a href="<?php echo htmlspecialchars($play_url); ?>" rel="noreferrer" target="_blank">Google Play</a>)</li>
                        <li><?php echo t('mobile_login.qr_step2'); ?></li>
                        <li><?php echo t('mobile_login.qr_step3'); ?></li>
                    </ol>
                </div>
            <?php };

            // On a phone "open in the app" first, on a computer the QR first.
            if ($platform === 'desktop') {
                $qrSection();
                $openSection();
            } else {
                $openSection();
                $qrSection();
            }
            ?>

            <div class="u-fs-12 u-muted u-ta-center u-lh-1-6">
                <i class="fas fa-lock"></i>
                <?php echo t('mobile_login.security_note'); ?>
                <?php echo htmlspecialchars(formatDateTime($expires_at)); ?>
            </div>
        <?php endif; ?>
    </div>
