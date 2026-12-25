<?php
?>
<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/login.css'); ?>">
<div class="auth-cards">
    <div class="auth-card login-card">
        <?php require __DIR__ . '/_brand.php'; ?>
        <?php require dirname(__DIR__, 2) . '/auth_error.php'; ?>
        <?php if (!empty($session_expired)): ?>
        <div class="alert alert-warning u-mb-16" role="status">
            <i class="fas fa-clock" aria-hidden="true"></i> <?php echo htmlspecialchars(t('login.session_expired')); ?>
        </div>
        <?php endif; ?>
        <p class="u-muted u-fs-13 u-text-center u-m-0-0-16"><?php echo t('sso_only.login_help'); ?></p>
        <a href="<?php echo h($sso_url); ?>" class="btn btn-primary u-w-100 u-jc-center u-p-14">
            <i class="fas fa-shield-alt"></i> <span><?php echo t('sso_only.login_button'); ?></span>
        </a>
        <?php require dirname(__DIR__, 2) . '/auth_support_contact.php'; ?>
    </div>
</div>
