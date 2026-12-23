<?php
/**
 * Widget: brand_logo — Site logo & brand title (adapts automatically to sidebar or header/footer).
 * Clicking the logo navigates to the home page (/) with a full browser refresh (bypasses SPA).
 */
$_brand_onclick = "if(!event.metaKey&&!event.ctrlKey&&!event.shiftKey&&!event.altKey&&event.button===0){event.preventDefault();if(typeof window.headerHasActiveCall==='function'&&window.headerHasActiveCall()&&typeof window.loadSPAPage==='function'){window.loadSPAPage('/',true);return;}if(window.location.pathname==='/'&&!window.location.search){window.location.reload();}else{window.location.assign('/');}}";
$_brand_tip = trim((string) $brand_sub) !== ''
    ? ((string) $brand_title . ' — ' . (string) $brand_sub)
    : (string) $brand_title;
$_brand_tip_esc = htmlspecialchars($_brand_tip, ENT_QUOTES);
?>
<?php if (!empty($site_logo_wide)): ?>
<a href="/" data-no-spa="true" onclick="<?php echo $_brand_onclick; ?>" class="brand brand-wide" data-tip="<?php echo $_brand_tip_esc; ?>" aria-label="<?php echo $_brand_tip_esc; ?>" style="text-decoration: none; color: inherit; cursor: pointer;">
    <img src="<?php echo htmlspecialchars($site_logo_image); ?>" alt="<?php echo htmlspecialchars($brand_title); ?>" class="<?php echo !empty($site_logo_image_dark) ? 'brand-logo-light' : ''; ?>">
    <?php if (!empty($site_logo_image_dark)): ?><img src="<?php echo htmlspecialchars($site_logo_image_dark); ?>" alt="<?php echo htmlspecialchars($brand_title); ?>" class="brand-logo-dark"><?php endif; ?>
</a>
<?php else: ?>
<a href="/" data-no-spa="true" onclick="<?php echo $_brand_onclick; ?>" class="brand" data-tip="<?php echo $_brand_tip_esc; ?>" aria-label="<?php echo $_brand_tip_esc; ?>" style="text-decoration: none; color: inherit; cursor: pointer;">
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
</a>
<?php endif; ?>
