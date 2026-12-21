<?php
/**
 * Ring groups view
 */
use PBX\Destinations\DestinationRegistry;
?>

<div class="card">
    <?php echo uiPageHeaderOpen('fa-users', t('ring_groups.title'), 'rgHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>

            <?php if (hasModulePermission('ring_groups', 'edit')): ?>
                <button class="btn btn-primary btn-sm" onclick="openCreateRgModal()" title="<?php echo t('ring_groups.new_group_btn'); ?>">
                    <i class="fas fa-plus-circle"></i> <?php echo t('ring_groups.new_group_btn'); ?>
                </button>
            <?php endif; ?>
<?php echo uiPageHeaderClose(); ?>

        <?php echo uiHelpBoxOpen('rgHelpBox', t('ring_groups.help_title')); ?>
        <p><?php echo t('ring_groups.help_body'); ?></p>
        <ul>
            <li><strong><?php echo t('ring_groups.help_mixed'); ?></strong> <?php echo t('ring_groups.help_mixed_desc'); ?></li>
            <li><strong><?php echo t('ring_groups.help_first_wins'); ?></strong> <?php echo t('ring_groups.help_first_wins_desc'); ?></li>
            <li><strong><?php echo t('ring_groups.help_internal_ext'); ?></strong> <?php echo t('ring_groups.help_internal_ext_desc'); ?></li>
        </ul>
<?php echo uiHelpBoxClose(); ?>

    <?php echo uiTableOpen([
        ['label' => t('ring_groups.col_ext'), 'class' => 'u-w-70'],
        t('common.group_name'),
        t('ring_groups.col_targets'),
        t('ring_groups.col_strategy'),
        t('ring_groups.col_time'),
        t('ring_groups.col_recording'),
        ['label' => t('my_phone.col_actions'), 'class' => 'text-right'],
    ]); ?>
                <?php if (empty($ring_groups)): ?>
                    <?php echo uiTableEmptyRow(7, t('ring_groups.empty'), 'fa-users'); ?>
                <?php else: ?>
                    <?php foreach ($ring_groups as $rg): ?>
                        <?php 
                        $num_array = array_map('trim', explode(',', $rg['numbers_list'] ?? ''));
                        $num_array = array_filter($num_array);
                        ?>
                        <tr>
                            <td><span class="badge badge-info u-fs-13"><i class="fas fa-phone-alt"></i> <?php echo htmlspecialchars($rg['group_number']); ?></span></td>
                            <td class="u-strong"><?php echo htmlspecialchars($rg['name']); ?></td>
                            <td>
                                <div class="u-d-flex u-gap-4 u-wrap">
                                    <?php foreach ($num_array as $num): ?>
                                        <?php if (strlen($num) > 6): ?>
                                            <span class="badge badge-warning" title="<?php echo t('ring_groups.external'); ?>"><i class="fas fa-globe"></i> <?php echo htmlspecialchars($num); ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-primary" title="<?php echo t('ring_groups.internal'); ?>"><i class="fas fa-phone"></i> <?php echo htmlspecialchars($num); ?></span>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td>
                                <?php if ($rg['ring_strategy'] === 'sequential'): ?>
                                    <span class="badge badge-secondary"><i class="fas fa-sort-numeric-down"></i> <?php echo t('common.sequential'); ?></span>
                                <?php elseif ($rg['ring_strategy'] === 'random'): ?>
                                    <span class="badge badge-warning"><i class="fas fa-random"></i> <?php echo t('ring_groups.random_short'); ?></span>
                                <?php else: ?>
                                    <span class="badge badge-success"><i class="fas fa-bell"></i> <?php echo t('common.all_together'); ?></span>
                                <?php endif; ?>
                                <?php if (($rg['member_filter'] ?? 'all') === 'not_in_call'): ?>
                                    <span class="badge badge-info"><i class="fas fa-phone-slash"></i> <?php echo h(t('ring_groups.filter_not_in_call')); ?></span>
                                <?php elseif (($rg['member_filter'] ?? 'all') === 'idle'): ?>
                                    <span class="badge badge-info"><i class="fas fa-user-check"></i> <?php echo h(t('ring_groups.filter_idle')); ?></span>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge badge-secondary"><?php echo (int)$rg['ring_timeout']; ?> <?php echo t('common.sec_short'); ?></span></td>
                            <td>
                                <?php if ((int)$rg['record_call'] === 1): ?>
                                    <span class="badge badge-danger" title="<?php echo t('ring_groups.recorded'); ?>"><i class="fas fa-microphone"></i> <?php echo t('ring_groups.col_recording'); ?></span>
                                <?php else: ?>
                                    <span class="text-muted u-fs-11">-</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
<div class="table-actions-cell"><?php echo uiStatusToggleForm($rg['id'], $rg['is_active'], 'ring_group_id'); ?>
                                <?php if (hasModulePermission('ring_groups', 'edit')): ?>
                                    <div class="u-d-inline-flex u-gap-4">
                                        <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick='openEditRgModal(<?php echo jsArg($rg); ?>)' title="<?php echo t('common.edit'); ?>">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <form method="POST" class="u-inline" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode(t('ring_groups.confirm_delete')), ENT_QUOTES); ?>);">
                                            <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                                            <input type="hidden" name="delete_ring_group" value="1">
                                            <input type="hidden" name="ring_group_id" value="<?php echo $rg['id']; ?>">
                                            <button type="submit" class="btn btn-icon btn-danger btn-sm" title="<?php echo t('common.delete'); ?>">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                <?php endif; ?></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>
</div>

<!-- Modal: add / edit ring group -->
<div class="modal-overlay" id="rgModal">
    <div class="modal-card u-maxw-600">
        <div class="modal-header">
            <h3 class="u-title" id="rgModalTitle"><i class="fas fa-users u-primary"></i> <?php echo t('ring_groups.modal_title'); ?></h3>
            <button class="btn btn-icon btn-secondary u-btn-pad" onclick="UIHelper.closeOverlayModal('rgModal')"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_ring_group" value="1">
                <input type="hidden" name="id" id="modal_rg_id" value="0">

                <div class="u-d-grid u-gtc-1fr-2fr u-gap-16">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('ring_groups.group_number'); ?></label>
                        <input type="text" name="group_number" id="modal_rg_number" class="form-control" placeholder="<?php echo t('common.eg'); ?> 7000" pattern="[0-9]{3,6}" required>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><?php echo t('common.group_name'); ?></label>
                        <input type="text" name="name" id="modal_rg_name" class="form-control" placeholder="<?php echo t('ring_groups.name_ph'); ?>" required>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('ring_groups.numbers'); ?></label>
                    <textarea name="numbers_list" id="modal_rg_numbers" class="form-control" rows="3" placeholder="<?php echo t('common.eg'); ?> 1001, 1002, 05051234567, 02129876543" required></textarea>
                    <small class="u-hint u-fs-11">
                        <?php echo t('ring_groups.numbers_hint'); ?>
                    </small>
                </div>

                <div class="u-grid-2">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('ring_groups.strategy'); ?></label>
                        <select name="ring_strategy" id="modal_rg_strategy" class="form-control">
                            <option value="ringall"><?php echo t('ring_groups.ringall'); ?></option>
                            <option value="sequential"><?php echo t('common.sequential_opt'); ?></option>
                            <option value="random"><?php echo t('ring_groups.random'); ?></option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><?php echo t('common.ring_timeout'); ?></label>
                        <div class="u-d-flex u-ai-center u-gap-6">
                            <input type="number" name="ring_timeout" id="modal_rg_timeout" class="form-control" value="30" min="5" max="300" required>
                            <span class="u-muted u-fs-12"><?php echo t('common.seconds'); ?></span>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="modal_rg_member_filter"><?php echo h(t('ring_groups.member_filter')); ?></label>
                    <select name="member_filter" id="modal_rg_member_filter" class="form-control">
                        <option value="all"><?php echo h(t('ring_groups.filter_all')); ?></option>
                        <option value="not_in_call"><?php echo h(t('ring_groups.filter_not_in_call')); ?></option>
                        <option value="idle"><?php echo h(t('ring_groups.filter_idle')); ?></option>
                    </select>
                    <small class="u-hint"><?php echo h(t('ring_groups.member_filter_help')); ?></small>
                </div>

                <div class="u-grid-2">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('ring_groups.cid_prefix'); ?></label>
                        <input type="text" name="cid_prefix" id="modal_rg_cid_prefix" class="form-control" placeholder="<?php echo t('ring_groups.cid_prefix_ph'); ?>">
                    </div>

                    <div class="form-group u-d-flex u-ai-flex-end u-pb-8">
                        <label class="form-label u-check-label u-m-0">
                            <input type="checkbox" name="record_call" id="modal_rg_record" value="1" checked class="u-check">
                            <span class="u-fw-600"><?php echo t('ring_groups.record'); ?></span>
                        </label>
                    </div>
                </div>

                <div class="u-grid-2">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('ring_groups.fallback'); ?></label>
                        <select name="fallback_dest_type" id="modal_rg_dest_type" class="form-control">
                            <?php foreach ($modules as $m): ?>
                                <option value="<?php echo htmlspecialchars($m['key']); ?>"><?php echo htmlspecialchars($m['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><?php echo t('common.target'); ?></label>
                        <select name="fallback_dest_id" id="modal_rg_dest_id" class="form-control">
                            <option value=""><?php echo t('chat.loading'); ?></option>
                        </select>
                    </div>
                </div>

                <div class="form-group u-mt-10">
                    <label class="form-label u-check-label">
                        <input type="checkbox" name="is_active" id="modal_rg_active" value="1" checked class="u-check">
                        <span class="u-fw-600"><?php echo t('common.group_active'); ?></span>
                    </label>
                </div>

                <?php echo uiModalFooter("UIHelper.closeOverlayModal('rgModal')", t('common.save'), '', 'fa-save'); ?>
            </form>
        </div>
    </div>
</div>

<script src="<?php echo asset('/assets/js/destinations_helper.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/ring_groups.js'); ?>"></script>
