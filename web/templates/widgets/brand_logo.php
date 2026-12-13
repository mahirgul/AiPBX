<?php
/**
 * Widget: brand_logo — Site logo & brand title (adapts automatically to sidebar or header/footer).
 */
?>
<?php if (!empty($site_logo_wide)): ?>
<div class="brand brand-wide" title="<?php echo htmlspecialchars($brand_title); ?>">
    <img src="<?php echo htmlspecialchars($site_logo_image); ?>" alt="<?php echo htmlspecialchars($brand_title); ?>" class="<?php echo !empty($site_logo_image_dark) ? 'brand-logo-light' : ''; ?>">
    <?php if (!empty($site_logo_image_dark)): ?><img src="<?php echo htmlspecialchars($site_logo_image_dark); ?>" alt="<?php echo htmlspecialchars($brand_title); ?>" class="brand-logo-dark"><?php endif; ?>
</div>
<?php else: ?>
<div class="brand">
    <div class="brand-icon">
        <?php if ($site_logo_type === 'image' && !empty($site_logo_image)): ?>
            <img src="<?php echo htmlspecialchars($site_logo_image); ?>" alt="Logo" class="<?php echo !empty($site_logo_image_dark) ? 'brand-logo-light' : ''; ?>" style="max-width: 100%; max-height: 100%; object-fit: contain;">
            <?php if (!empty($site_logo_image_dark)): ?><img src="<?php echo htmlspecialchars($site_logo_image_dark); ?>" alt="Logo" class="brand-logo-dark" style="max-width: 100%; max-height: 100%; object-fit: contain;"><?php endif; ?>
        <?php else: ?>
            <i class="fas <?php echo htmlspecialchars($site_logo_icon); ?>"></i>
        <?php endif; ?>
    </div>
    <div class="brand-text-wrapper">
        <div class="brand-title"><?php echo htmlspecialchars($brand_title); ?></div>
        <div class="brand-sub"><?php echo htmlspecialchars($brand_sub); ?></div>
    </div>
</div>
<?php endif; ?>
