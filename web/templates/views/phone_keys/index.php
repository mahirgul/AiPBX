<?php
/**
 * Key layout of one user's desk phone: the phone's keys and its expansion
 * module pages, drawn by the model's key count (PhoneModels).
 *
 * @var array $users
 * @var array|null $user
 * @var string $model
 * @var array $keys
 */
$canEdit = hasModulePermission('phones', 'edit');
$csrf = getCSRFToken();
$pages = [];
for ($page = 0; $page < PhoneModels::pageCount($model); $page++) {
    $pages[] = [
        'page' => $page,
        'count' => PhoneModels::keysOnPage($model, $page),
        'title' => $page === 0 ? t('phones.keys_page_phone') : sprintf(t('phones.keys_page_module'), $page),
    ];
}
?>
<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/phones.css'); ?>">

<div class="card">
    <?php echo uiPageHeaderOpen('fa-th', t('phones.keys_title'), 'phoneKeysHelpBox'); ?>
<?php if ($user): ?>
                <span class="badge badge-info u-ml-8"><?php echo htmlspecialchars($user['extension'] . ' — ' . $user['full_name']); ?></span>
            <?php endif; ?>
<?php echo uiPageHeaderActions(); ?>
<a href="/phones" class="btn btn-secondary btn-sm" title="<?php echo t('phones.title'); ?>"><i class="fas fa-phone"></i> <?php echo t('phones.title'); ?></a>
<?php echo uiPageHeaderClose(); ?>
<?php echo uiHelpBoxOpen('phoneKeysHelpBox', t('common.module_guide')); ?><?php echo t('phone_keys.help_body'); ?><?php echo uiHelpBoxClose(); ?>

    <form method="GET" class="phone-keys-toolbar">
        <div class="form-group">
            <label class="form-label"><?php echo t('phones.col_extension'); ?></label>
            <select name="user" class="form-control" onchange="this.form.submit()">
                <option value="0">—</option>
                <?php foreach ($users as $u): ?>
                    <option value="<?php echo (int) $u['id']; ?>" <?php echo $user && (int) $user['id'] === (int) $u['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($u['extension'] . ' — ' . $u['full_name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label class="form-label"><?php echo t('phones.col_model'); ?></label>
            <select name="model" class="form-control" onchange="this.form.submit()">
                <?php foreach (PhoneModels::MODELS as $key => $m): ?>
                    <option value="<?php echo htmlspecialchars($key); ?>" <?php echo $key === $model ? 'selected' : ''; ?>><?php echo htmlspecialchars($m['label']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </form>

    <p class="text-muted u-fs-12"><?php echo t('phones.keys_desc'); ?></p>
    <?php if (PhoneModels::vendorOf($model) === 'grandstream'): ?>
        <?php $gsLayout = GrandstreamKeys::layout((string) $model); ?>
        <?php if ($gsLayout === null && PhoneModels::keysOnPage((string) $model, 0) > GrandstreamTemplate::LEGACY_KEYS): ?>
            <p class="text-muted u-fs-12"><i class="fas fa-info-circle"></i> <?php echo sprintf(t('phones.keys_gs_limit'), GrandstreamTemplate::LEGACY_KEYS); ?></p>
        <?php endif; ?>
        <?php $gsTypes = GrandstreamKeys::types((string) $model); ?>
        <?php if (PhoneModels::keysOnPage((string) $model, 0) > 0 && count($gsTypes) < count(GrandstreamKeys::TYPES)): ?>
            <p class="text-muted u-fs-12"><i class="fas fa-info-circle"></i> <?php echo sprintf(t('phones.keys_gs_types'), implode(', ', array_map(static fn(string $type): string => t('js.phones.key_' . $type), $gsTypes))); ?></p>
        <?php endif; ?>
        <?php if (isset($gsLayout['speed'])): ?>
            <p class="text-muted u-fs-12"><i class="fas fa-info-circle"></i> <?php echo sprintf(t('phones.keys_gs_speed'), $gsLayout['mpk'] + $gsLayout['vpk'], $gsLayout['speed']); ?></p>
        <?php elseif ($gsLayout !== null && $gsLayout['mpk'] > 0): ?>
            <p class="text-muted u-fs-12"><i class="fas fa-info-circle"></i> <?php echo sprintf(t('phones.keys_gs_order'), $gsLayout['mpk'], $gsLayout['mpk'] + 1); ?></p>
        <?php endif; ?>
    <?php endif; ?>

    <?php
    // A second number needs a key of the type Line to sit on.
    $hasLineKeys = PhoneModels::keysOnPage((string) $model, 0) > 0
        && (PhoneModels::vendorOf((string) $model) !== 'grandstream' || in_array('line', GrandstreamKeys::types((string) $model), true));
    $lineAccounts = $hasLineKeys ? PhoneModels::accountCount((string) $model) : 1;
    ?>
    <?php if ($lineAccounts > 1): ?>
        <p class="text-muted u-fs-12"><i class="fas fa-info-circle"></i> <?php echo sprintf(t('phones.keys_line_accounts'), $lineAccounts - 1); ?></p>
    <?php endif; ?>

    <?php if (!$user): ?>
        <div class="text-center text-muted u-p-30"><i class="fas fa-hand-pointer fa-2x"></i><br><br><?php echo t('phones.keys_pick_user'); ?></div>
    <?php else: ?>
        <form method="POST" id="phoneKeysForm" onsubmit="return collectPhoneKeys();">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="user_id" value="<?php echo (int) $user['id']; ?>">
            <input type="hidden" name="keys_json" id="phone_keys_json" value="[]">
            <div id="phoneKeysPages"></div>
            <?php if ($canEdit): ?>
                <button type="submit" name="save_keys" value="1" class="btn btn-primary"><i class="fas fa-save"></i> <?php echo t('common.save'); ?></button>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</div>

<?php if ($user && $canEdit): ?>
<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-copy u-primary"></i> <?php echo t('phones.keys_copy_title'); ?></div>
    </div>
    <form method="POST" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode(t('phones.keys_copy_confirm')), ENT_QUOTES); ?>);">
        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
        <input type="hidden" name="user_id" value="<?php echo (int) $user['id']; ?>">
        <p class="text-muted u-fs-12"><?php echo t('phones.keys_copy_desc'); ?></p>
        <div class="form-group">
            <?php
            $pkCopyItems = [];
            foreach ($users as $u) {
                if ((int) $u['id'] === (int) $user['id']) continue;
                $full = trim((string) ($u['full_name'] ?? ''));
                $ext = trim((string) ($u['extension'] ?? ''));
                $pkCopyItems[] = [
                    'value' => (string) ((int) $u['id']),
                    'label' => $full !== '' ? $full : $ext,
                    'sub' => $ext,
                ];
            }
            echo uiCheckPicker([
                'name' => 'to_users[]',
                'id' => 'phone_keys_to_users',
                'items' => $pkCopyItems,
                'max_height' => 220,
            ]);
            ?>
        </div>
        <button type="submit" name="copy_keys" value="1" class="btn btn-secondary"><i class="fas fa-copy"></i> <?php echo t('phones.keys_copy_btn'); ?></button>
    </form>
</div>
<?php endif; ?>

<script>
window.PHONE_KEYS = <?php echo json_encode([
    'pages' => $pages,
    'keys' => $keys,
    'types' => PhoneProvisionService::KEY_TYPES,
    'accounts' => $lineAccounts,
    'editable' => $canEdit,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
<script src="<?php echo asset('/assets/js/phone_keys.js'); ?>"></script>
