/* Page script of templates/views/brand_settings/index.php */

function toggleLogoTypeFields() {
    const type = document.getElementById('logo_type_select').value;
    document.getElementById('logo_icon_field').style.display = (type === 'icon') ? '' : 'none';
    document.getElementById('logo_image_field').style.display = (type === 'image') ? '' : 'none';
    document.getElementById('logo_dark_image_field').style.display = (type === 'image') ? '' : 'none';
    document.getElementById('logo_style_field').style.display = (type === 'image') ? '' : 'none';
    updateBrandPreview();
}

function syncPreviewBox(box, imgId, iconId, type, iconName) {
    if (!box) return;
    if (type === 'icon') {
        const icon = document.createElement('i');
        icon.id = iconId;
        icon.className = 'fas ' + iconName.replace(/[^a-z0-9-]/gi, '') + ' u-fs-28 u-primary';
        box.replaceChildren(icon);
        return;
    }
    const src = box.dataset.logoSrc || '';
    if (src) {
        const img = document.createElement('img');
        img.id = imgId;
        img.className = 'u-maxw-100pc u-maxh-100pc u-object-fit-contain';
        img.src = src;
        img.alt = 'Logo';
        box.replaceChildren(img);
    }
}

function updateBrandPreview() {
    const type = document.getElementById('logo_type_select').value;
    const iconName = document.getElementById('logo_icon_input').value.trim() || 'fa-network-wired';
    syncPreviewBox(document.getElementById('brand_logo_preview_box'), 'logo_preview_img', 'logo_preview_icon', type, iconName);
    syncPreviewBox(document.getElementById('brand_logo_dark_preview_box'), 'logo_dark_preview_img', 'logo_dark_preview_icon', type, iconName);
}

function setPreviewImageSrc(imgId, src) {
    const existing = document.getElementById(imgId);
    if (!existing) return;
    if (existing.tagName === 'IMG') {
        existing.src = src;
    } else {
        const img = document.createElement('img');
        img.id = imgId;
        img.className = 'u-maxw-100pc u-maxh-100pc u-object-fit-contain';
        img.src = src;
        existing.replaceWith(img);
    }
}

function previewFileInput(input, imgId) {
    if (!input.files || !input.files[0]) return;
    const reader = new FileReader();
    reader.onload = function(e) {
        const src = e.target.result;
        setPreviewImageSrc(imgId, src);
        if (imgId === 'logo_preview_img') {
            const lightBox = document.getElementById('brand_logo_preview_box');
            if (lightBox) lightBox.dataset.logoSrc = src;
            const darkBox = document.getElementById('brand_logo_dark_preview_box');
            if (darkBox && darkBox.dataset.customDark !== '1') {
                darkBox.dataset.logoSrc = src;
                setPreviewImageSrc('logo_dark_preview_img', src);
            }
        } else if (imgId === 'logo_dark_preview_img') {
            const darkBox = document.getElementById('brand_logo_dark_preview_box');
            if (darkBox) {
                darkBox.dataset.customDark = '1';
                darkBox.dataset.logoSrc = src;
            }
        }
    };
    reader.readAsDataURL(input.files[0]);
}

function syncColorText(which) {
    document.getElementById(which + '_color_text').value = document.getElementById(which + '_color_picker').value;
    updateColorPreviewButtons();
}
function syncColorPicker(which) {
    const val = document.getElementById(which + '_color_text').value;
    if (/^#[0-9A-Fa-f]{6}$/.test(val)) {
        document.getElementById(which + '_color_picker').value = val;
    }
    updateColorPreviewButtons();
}
function updateColorPreviewButtons() {
    const p = document.getElementById('primary_color_text').value;
    const s = document.getElementById('secondary_color_text').value;
    document.getElementById('preview_btn_primary').style.background = /^#[0-9A-Fa-f]{6}$/.test(p) ? p : 'var(--primary)';
    document.getElementById('preview_btn_secondary').style.background = /^#[0-9A-Fa-f]{6}$/.test(s) ? s : 'var(--secondary)';
}
function resetBrandColors() {
    document.getElementById('primary_color_text').value = '';
    document.getElementById('secondary_color_text').value = '';
    document.getElementById('primary_color_picker').value = '#0284c7';
    document.getElementById('secondary_color_picker').value = '#2563eb';
    updateColorPreviewButtons();
}
