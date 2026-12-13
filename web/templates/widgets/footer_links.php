<?php
/**
 * Widget: footer_links — Version/MIT license modal button and GitHub link.
 */
?>
<button type="button" class="footer-stat-pill u-muted u-fs-11" onclick="openAipbxLicenseModal()" style="cursor:pointer; font-weight:600;" title="<?php echo htmlspecialchars(t('license.modal_title', 'Open Source License & Disclaimer')); ?>">
    <i class="fas fa-balance-scale" style="margin-right:4px;"></i>v<?php echo htmlspecialchars(AIPBX_VERSION); ?> · MIT
</button>
<a href="https://github.com/mahirgul/AiPBX" target="_blank" rel="noopener noreferrer" class="footer-stat-pill u-muted u-fs-11" style="text-decoration:none; font-weight:600;" title="GitHub - mahirgul/AiPBX">
    <i class="fab fa-github" style="margin-right:4px;"></i>GitHub
</a>
