<?php
/**
 * My phone & call management view
 */

$ext = $ext ?? '';
$details = $extDetails ?? [];
$isDnd = !empty($details['dnd_enabled']);
$isCallScreening = !empty($details['call_screening_enabled']);
$autoAnswerMode = (string) ($details['auto_answer_mode'] ?? 'off');
$autoAnswerAllowed = (string) ($details['auto_answer_allowed'] ?? '');
$cfNum = $details['call_forward_number'] ?? '';
$cfBusyNum = $details['cf_busy_number'] ?? '';
$cfNoAnsNum = $details['cf_noanswer_number'] ?? '';
$cfTimeout = intval($details['cf_noanswer_timeout'] ?? 20);
if ($cfTimeout < 5 || $cfTimeout > 120) {
    $cfTimeout = 20;
}
$phoneMode = $details['allowed_phone_mode'] ?? 'both';
$activeModes = parsePhoneModes($details['allowed_phone_mode'] ?? 'both');
$hasActiveCf = !empty($cfNum) || !empty($cfBusyNum) || !empty($cfNoAnsNum);
$currentTab = $tab ?? 'history';
$stats = $stats ?? [];
$calls = $calls ?? [];
$filter = $filter ?? 'all';
$search = $search ?? '';
$vmMessages = $voicemailMessages ?? [];
$vmEnabled = (int)($details['voicemail_enabled'] ?? 1);
$vmPin = $details['voicemail_pin'] ?? '';
$vmEmail = $details['voicemail_email'] ?? '';
$vmNotify = (int)($details['voicemail_email_notify'] ?? 1);
$vmAccountEmail = trim((string)($details['email'] ?? ''));
$vmAttach = (int)($details['voicemail_attach_audio'] ?? 1);
$vmNa = (int)($details['vm_on_noanswer'] ?? 0);
$vmBusy = (int)($details['vm_on_busy'] ?? 0);
$vmUnavail = (int)($details['vm_on_unavail'] ?? 0);
$vmAlways = (int)($details['vm_always'] ?? 0);
$isFaxUser = (userHasRole('fax_user') || ($details['extension_type'] ?? '') === 'fax');
if ($isFaxUser && ($currentTab ?? '') === 'voicemail') {
    $currentTab = 'history';
}
if ($ext === '') {
    $currentTab = 'appearance';
}
require_once dirname(__DIR__, 3) . '/src/services/ui/LayoutThemeService.php';
$alwaysShowKeypad = LayoutThemeService::userPrefFlag('always_show_keypad');
?>

<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/my_phone.css'); ?>">

<!-- 1. Top extension & status bar -->
    <div class="card tabbed-page my-phone-header-card" data-always-show-keypad="<?php echo $alwaysShowKeypad ? '1' : '0'; ?>">
        <?php echo uiPageHeaderOpen('fa-phone-alt', '', 'myPhoneHelpBox'); ?>
        <?php if ($ext !== ''): ?>
            <span class="my-phone-ext-pill"><?php echo htmlspecialchars($ext); ?></span>
        <?php endif; ?>
        <?php echo uiPageHeaderActions(); ?>
            <!-- WebRTC status pill -->
            <?php
            $isWebrtcOnline = !empty($webrtcIdle);
            $webrtcStatusLabel = $isWebrtcOnline ? t('my_phone.webrtc_status_online') : t('my_phone.webrtc_status_offline');
            $webrtcTip = 'WebRTC: ' . $webrtcStatusLabel;
            ?>
            <button type="button" id="my-phone-webrtc-pill" class="ui-status-icon-pill <?php echo $isWebrtcOnline ? 'status-success' : 'status-muted'; ?>" data-tip="<?php echo htmlspecialchars($webrtcTip, ENT_QUOTES); ?>" data-tip-tap="1" aria-label="<?php echo htmlspecialchars($webrtcTip, ENT_QUOTES); ?>">
                <i class="fas fa-globe" aria-hidden="true"></i>
                <span id="my-phone-webrtc-text" class="sr-only"><?php echo htmlspecialchars($webrtcStatusLabel); ?></span>
            </button>
            <!-- SIP status pill -->
            <?php
            $isSipOnline = !empty($sipIdle);
            $sipStatusLabel = $isSipOnline ? t('my_phone.sip_status_online') : t('my_phone.sip_status_offline');
            $sipTip = 'SIP: ' . $sipStatusLabel;
            ?>
            <button type="button" class="ui-status-icon-pill <?php echo $isSipOnline ? 'status-success' : 'status-muted'; ?>" data-tip="<?php echo htmlspecialchars($sipTip, ENT_QUOTES); ?>" data-tip-tap="1" aria-label="<?php echo htmlspecialchars($sipTip, ENT_QUOTES); ?>">
                <i class="fas fa-phone-square-alt" aria-hidden="true"></i>
            </button>
            <!-- Mobile status pill -->
            <?php
            $isMobileOnline = !empty($mobileIdle);
            $mobileStatusLabel = $isMobileOnline ? t('my_phone.mobile_status_online') : t('my_phone.mobile_status_offline');
            $mobileTip = t('my_phone.lbl_mobile') . ': ' . $mobileStatusLabel;
            ?>
            <button type="button" class="ui-status-icon-pill <?php echo $isMobileOnline ? 'status-success' : 'status-muted'; ?>" data-tip="<?php echo htmlspecialchars($mobileTip, ENT_QUOTES); ?>" data-tip-tap="1" aria-label="<?php echo htmlspecialchars($mobileTip, ENT_QUOTES); ?>">
                <i class="fas fa-mobile-alt" aria-hidden="true"></i>
            </button>
            <?php if (!$isFaxUser): ?>
                <button type="button" class="ui-status-icon-pill u-pointer" onclick="openQrLoginModal()" data-tip="<?php echo htmlspecialchars(t('my_phone.show_qr'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('my_phone.show_qr'), ENT_QUOTES); ?>">
                    <i class="fas fa-qrcode" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
            <!-- DND badge -->
            <?php if ($isDnd): ?>
                <button type="button" class="ui-status-icon-pill status-danger" data-tip="<?php echo htmlspecialchars(t('my_phone.dnd_on'), ENT_QUOTES); ?>" data-tip-tap="1" aria-label="<?php echo htmlspecialchars(t('my_phone.dnd_on'), ENT_QUOTES); ?>">
                    <i class="fas fa-minus-circle" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
            <!-- Call forwarding badge -->
            <?php if ($cfNum !== ''): ?>
                <?php $cfTip = t('my_phone.cf_status_active') . ': ' . $cfNum; ?>
                <button type="button" class="ui-status-icon-pill status-warning" data-tip="<?php echo htmlspecialchars($cfTip, ENT_QUOTES); ?>" data-tip-tap="1" aria-label="<?php echo htmlspecialchars($cfTip, ENT_QUOTES); ?>">
                    <i class="fas fa-share" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
<?php echo uiPageHeaderClose(); ?>
<?php echo uiHelpBoxOpen('myPhoneHelpBox', t('common.module_guide')); ?>
    <p class="u-m-0<?php echo !$isFaxUser ? ' u-mb-8' : ''; ?>"><?php echo t('my_phone.help_body'); ?></p>
    <?php if (!$isFaxUser): ?>
        <p class="u-m-0 u-mb-6"><?php echo t('my_phone.vm_desc'); ?></p>
        <ul class="u-m-0 u-pl-20 u-fs-12 u-lh-1-6">
            <li><strong><?php echo t('my_phone.vm_internal'); ?>:</strong> <code>*97</code></li>
            <li><strong><?php echo t('my_phone.vm_remote'); ?>:</strong> <code>*98</code></li>
        </ul>
    <?php endif; ?>
<?php echo uiHelpBoxClose(); ?>

    <?php if ($ext === ''): ?>
        <div class="alert alert-info u-mb-16">
            <i class="fas fa-phone-slash" aria-hidden="true"></i>
            <div>
                <strong><?php echo t('my_phone.no_extension'); ?></strong>
                <div class="u-muted u-fs-12 u-mt-2"><?php echo t('my_phone.no_extension_help'); ?></div>
            </div>
        </div>
    <?php endif; ?>

        <!-- 3. Tab navigation buttons -->
        <?php
        $myPhoneTabs = [];
        if ($ext !== '') {
            $myPhoneTabs['history'] = ['label' => t('my_phone.tab_history'), 'icon' => 'fa-history', 'badge' => (string) count($calls)];
            $myPhoneTabs['calls'] = ['label' => t('my_phone.tab_calls'), 'icon' => 'fa-phone-alt'] + (($isDnd || $hasActiveCf) ? ['badge_html' => '<i class="fas fa-check"></i> ' . htmlspecialchars(t('common.active')), 'badge_class' => 'badge-warning'] : []);
            $myPhoneTabs['settings'] = ['label' => t('my_phone.tab_settings'), 'icon' => 'fa-sliders-h'];
        }
        $myPhoneTabs['appearance'] = ['label' => t('brand_settings.tab_layout'), 'icon' => 'fa-layer-group'];
        if ($ext !== '' && !$isFaxUser) {
            $myPhoneTabs['voicemail'] = ['label' => t('my_phone.tab_voicemail'), 'icon' => 'fa-voicemail', 'badge' => (string) count($vmMessages), 'badge_class' => !empty($vmMessages) ? 'badge-danger' : 'badge-secondary'];
        }
        echo uiTabs($myPhoneTabs, $currentTab);
        ?>

    <?php if ($ext !== ''): ?>
        <!-- TAB 1: MY CALL HISTORY (wide & modern data table) -->
        <div id="tab-pane-history" class="card" data-tab-pane="history"<?php echo $currentTab === 'history' ? '' : ' hidden'; ?>>
            <form method="GET" action="/my-phone" id="myPhoneFilterForm" hidden>
                <input type="hidden" name="tab" value="history">
                <input type="hidden" name="filter" id="myPhoneFilterInput" value="<?php echo htmlspecialchars($filter); ?>">
                <input type="hidden" name="q" value="<?php echo htmlspecialchars($search); ?>">
            </form>

            <div data-dt-before="myPhoneHistoryTable" hidden>
                <div class="my-phone-filter-buttons" role="group" aria-label="<?php echo htmlspecialchars(t('common.filter'), ENT_QUOTES); ?>">
                    <button type="button" onclick="setMyPhoneFilter('all')" class="my-phone-filter-pill <?php echo $filter === 'all' ? 'is-active' : ''; ?>" data-tip="<?php echo htmlspecialchars(t('my_phone.filter_all'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('my_phone.filter_all'), ENT_QUOTES); ?>"><i class="fas fa-border-all" aria-hidden="true"></i></button>
                    <button type="button" onclick="setMyPhoneFilter('in')" class="my-phone-filter-pill <?php echo $filter === 'in' ? 'is-active' : ''; ?>" data-tip="<?php echo htmlspecialchars(t('my_phone.filter_in'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('my_phone.filter_in'), ENT_QUOTES); ?>"><i class="fas fa-arrow-down u-success" aria-hidden="true"></i></button>
                    <button type="button" onclick="setMyPhoneFilter('out')" class="my-phone-filter-pill <?php echo $filter === 'out' ? 'is-active' : ''; ?>" data-tip="<?php echo htmlspecialchars(t('my_phone.filter_out'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('my_phone.filter_out'), ENT_QUOTES); ?>"><i class="fas fa-arrow-up u-primary" aria-hidden="true"></i></button>
                    <button type="button" onclick="setMyPhoneFilter('missed')" class="my-phone-filter-pill <?php echo $filter === 'missed' ? 'is-active' : ''; ?>" data-tip="<?php echo htmlspecialchars(t('my_phone.filter_missed'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('my_phone.filter_missed'), ENT_QUOTES); ?>"><i class="fas fa-phone-slash u-danger" aria-hidden="true"></i></button>
                </div>
            </div>
            <?php if ($search !== '' || $filter !== 'all'): ?>
                <div data-dt-after="myPhoneHistoryTable" hidden>
                    <a href="/my-phone?tab=history" data-spa-reload="true" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo htmlspecialchars(t('common.reset'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('common.reset'), ENT_QUOTES); ?>"><i class="fas fa-undo" aria-hidden="true"></i></a>
                </div>
            <?php endif; ?>

            <!-- Rich data table in the CDR style -->
            <?php echo uiTableOpen([
                t('my_phone.col_date'),
                t('my_phone.col_direction'),
                t('my_phone.col_party'),
                ['label' => t('my_phone.col_device'), 'class' => 'col-hide-mobile'],
                t('my_phone.col_duration'),
                t('my_phone.col_status'),
                ['label' => t('common.actions'), 'class' => 'text-right'],
            ], [
                'id' => 'myPhoneHistoryTable',
                'attrs' => 'data-dt-server-form="myPhoneFilterForm" data-dt-server-q="' . htmlspecialchars($search, ENT_QUOTES) . '"',
            ]); ?>
                        <?php if (empty($calls)): ?>
                            <?php echo uiTableEmptyRow(7, t('my_phone.no_calls'), 'fa-history'); ?>
                        <?php else: ?>
                            <?php
                            $formatDuration = fn(int $sn) => sprintf('%02d:%02d', intdiv($sn, 60), $sn % 60);
                            foreach ($calls as $c):
                                $dir = $c['direction'];
                                $bill = (int)$c['billsec'];
                                $ring = (int)($c['ring_sec'] ?? 0);
                                $dur = (int)$c['duration'];
                                $rawParty = (string) ($c['party'] ?? '');
                                $party = htmlspecialchars($rawParty);
                                $partyName = htmlspecialchars($c['party_name'] ?? '');
                                $dev = $c['device_type'] ?? '';
                                $hasRec = !empty($c['has_recording']);

                                // Status Badge Color
                                $disp = $c['disposition'];
                                if ($disp === 'ANSWERED') {
                                    $badgeClass = 'badge-success';
                                    $dispLabel = t('my_phone.disp_answered');
                                } elseif ($disp === 'BUSY') {
                                    $badgeClass = 'badge-info';
                                    $dispLabel = t('my_phone.disp_busy');
                                } elseif (in_array($disp, ['NO ANSWER', 'NOANSWER', 'CANCEL'])) {
                                    $badgeClass = 'badge-warning';
                                    $dispLabel = t('my_phone.disp_noanswer');
                                } else {
                                    $badgeClass = 'badge-danger';
                                    $dispLabel = htmlspecialchars($disp);
                                }
                            ?>
                                <tr>
                                    <!-- Date & time -->
                                    <td class="u-fw-600 u-nowrap">
                                        <?php echo htmlspecialchars(formatDateTime($c['calldate'], true)); ?>
                                    </td>

                                    <!-- Direction badge -->
                                    <td>
                                        <?php if ($dir === 'in'): ?>
                                            <span class="badge u-bg-rgba-16-185-129-0-15 u-success u-bd-1-solid-rgba-16-185-129-0-35 u-fs-11 u-fw-600 u-p-4-8 u-r-8 u-d-inline-flex u-ai-center u-gap-4">
                                                <i class="fas fa-arrow-down"></i> <?php echo t('my_phone.filter_in'); ?>
                                            </span>
                                        <?php elseif ($dir === 'out'): ?>
                                            <span class="badge u-bg-rgba-59-130-246-0-15 u-info u-bd-1-solid-rgba-59-130-246-0-35 u-fs-11 u-fw-600 u-p-4-8 u-r-8 u-d-inline-flex u-ai-center u-gap-4">
                                                <i class="fas fa-arrow-up"></i> <?php echo t('my_phone.filter_out'); ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="badge u-bg-rgba-239-68-68-0-15 u-danger u-bd-1-solid-rgba-239-68-68-0-35 u-fs-11 u-fw-600 u-p-4-8 u-r-8 u-d-inline-flex u-ai-center u-gap-4">
                                                <i class="fas fa-phone-slash"></i> <?php echo t('my_phone.filter_missed'); ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Other party -->
                                    <td>
                                        <div class="u-fw-700 u-primary u-fs-13-5 u-d-flex u-ai-center u-gap-6">
                                            <i class="fas fa-phone-alt u-fs-11 u-opacity-0-7"></i>
                                            <span><?php echo $party; ?></span>
                                        </div>
                                        <?php if (!empty($partyName) && $partyName !== $party): ?>
                                            <div class="u-fs-11 u-muted u-mt-2">
                                                <i class="fas fa-user u-fs-10 u-mr-3"></i><?php echo $partyName; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Device -->
                                    <td class="col-hide-mobile">
                                        <?php if ($dev === 'mobil'): ?>
                                            <span class="badge u-bg-rgba-13-202-240-0-15 u-teal u-bd-1-solid-rgba-13-202-240-0-35 u-fs-11 u-fw-600 u-p-4-8 u-r-8 u-d-inline-flex u-ai-center u-gap-4">
                                                <i class="fas fa-mobile-alt"></i> <?php echo t('my_phone.lbl_mobile'); ?>
                                            </span>
                                        <?php elseif ($dev === 'webrtc'): ?>
                                            <span class="badge u-bg-rgba-16-185-129-0-15 u-success u-bd-1-solid-rgba-16-185-129-0-35 u-fs-11 u-fw-600 u-p-4-8 u-r-8 u-d-inline-flex u-ai-center u-gap-4">
                                                <i class="fas fa-desktop"></i> WebRTC
                                            </span>
                                        <?php elseif ($dev === 'sip'): ?>
                                            <span class="badge u-bg-rgba-100-116-139-0-15 u-muted u-bd-1-solid-rgba-100-116-139-0-35 u-fs-11 u-fw-600 u-p-4-8 u-r-8 u-d-inline-flex u-ai-center u-gap-4">
                                                <i class="fas fa-phone-alt"></i> SIP
                                            </span>
                                        <?php else: ?>
                                            <span class="u-muted u-fs-12">-</span>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Duration -->
                                    <td>
                                        <?php if ($disp === 'ANSWERED'): ?>
                                            <div class="u-mono u-fs-13 u-fw-700 u-success">
                                                <i class="fas fa-phone-volume u-fs-11 u-mr-4"></i><?php echo $formatDuration($bill); ?>
                                            </div>
                                            <div class="u-fs-11 u-muted u-mt-2 u-nowrap">
                                                <?php echo t('my_phone.ring'); ?>: <?php echo $formatDuration($ring); ?> • <?php echo t('my_phone.total'); ?>: <?php echo $formatDuration($dur); ?>
                                            </div>
                                        <?php elseif (in_array($disp, ['NO ANSWER', 'NOANSWER', 'CANCEL', 'BUSY'])): ?>
                                            <div class="u-mono u-fs-12 u-warning u-fw-600">
                                                <i class="fas fa-bell u-fs-10 u-mr-3"></i><?php echo t('my_phone.ring'); ?>: <?php echo $formatDuration($ring > 0 ? $ring : $dur); ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="u-muted u-fs-12 u-mono">-</span>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Status -->
                                    <td>
                                        <span class="badge <?php echo $badgeClass; ?> u-fs-11">
                                            <?php echo $dispLabel; ?>
                                        </span>
                                    </td>

                                    <!-- Aksiyonlar -->
                                    <td class="text-right u-nowrap">
                                        <div class="table-actions-cell">
                                            <?php if ($hasRec): ?>
                                                <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="playCdrAudio(<?php echo (int) $c['id']; ?>, <?php echo jsArg($rawParty); ?>, <?php echo jsArg(formatDateTime($c['calldate'])); ?>)" data-tip="<?php echo h(t('my_phone.listen_recording')); ?>" aria-label="<?php echo h(t('my_phone.listen_recording')); ?>">
                                                    <i class="fas fa-play"></i>
                                                </button>
                                                <a href="/api/cc_audio.php?id=<?php echo (int) $c['id']; ?>&amp;download=1" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo h(t('my_phone.download_recording')); ?>" aria-label="<?php echo h(t('my_phone.download_recording')); ?>">
                                                    <i class="fas fa-download"></i>
                                                </a>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-sm btn-outline-success u-r-8 u-fw-600 u-d-inline-flex u-ai-center u-gap-4" onclick="callTargetNumber(<?php echo jsArg($rawParty); ?>)" data-tip="<?php echo h(sprintf(t('my_phone.call_number'), $rawParty)); ?>" aria-label="<?php echo h(sprintf(t('my_phone.call_number'), $rawParty)); ?>">
                                                <i class="fas fa-phone"></i> <?php echo t('my_phone.btn_call'); ?>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    <?php echo uiTableClose(); ?>
        </div>

        <!-- TAB: Call settings (general, forwarding, voicemail) -->
        <div id="tab-pane-calls" class="my-phone-settings-grid" data-tab-pane="calls"<?php echo $currentTab === 'calls' ? '' : ' hidden'; ?>>
            <!-- Settings cards share one form (display: contents) so any Save stores every setting. -->
            <form method="POST" action="/my-phone" class="my-phone-settings-form">
                <input type="hidden" name="action" value="save_settings">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">

            <!-- Card: DND, call screening & auto-answer -->
            <div class="card u-p-24 u-r-12">
                <h3 class="u-fs-16 u-fw-700 u-mb-16 u-text-main u-d-flex u-ai-center u-gap-8">
                    <i class="fas fa-sliders-h u-primary"></i> <?php echo t('my_phone.tab_calls'); ?>
                </h3>

                <!-- Do not disturb -->
                <div class="u-pb-12 u-mb-14 u-border-bottom-1-solid-border-color">
                    <label class="u-d-flex u-ai-center u-jc-space-between u-gap-12 u-pointer u-m-0">
                        <span class="u-fw-600 u-fs-13 u-text-main u-d-flex u-ai-center u-gap-8">
                            <i class="fas fa-minus-circle u-danger"></i> <?php echo t('my_phone.dnd_label'); ?>
                            <?php echo uiHint(t('my_phone.dnd_desc')); ?>
                        </span>
                        <input class="u-w-20 u-h-20 u-pointer u-flex-shrink-0" type="checkbox" name="dnd_enabled" value="1" <?php echo $isDnd ? 'checked' : ''; ?>>
                    </label>
                </div>

                <!-- Call screening -->
                <div class="u-pb-12 u-mb-14 u-border-bottom-1-solid-border-color">
                    <label class="u-d-flex u-ai-center u-jc-space-between u-gap-12 u-pointer u-m-0">
                        <span class="u-fw-600 u-fs-13 u-text-main u-d-flex u-ai-center u-gap-8">
                            <i class="fas fa-user-shield u-primary"></i> <?php echo t('my_phone.call_screening_label'); ?>
                            <?php echo uiHint(t('my_phone.call_screening_desc')); ?>
                        </span>
                        <input class="u-w-20 u-h-20 u-pointer u-flex-shrink-0" type="checkbox" name="call_screening_enabled" value="1" <?php echo $isCallScreening ? 'checked' : ''; ?>>
                    </label>
                </div>

                <!-- Always show header keypad -->
                <div class="u-pb-12 u-mb-14 u-border-bottom-1-solid-border-color">
                    <label class="u-d-flex u-ai-center u-jc-space-between u-gap-12 u-pointer u-m-0">
                        <span class="u-fw-600 u-fs-13 u-text-main u-d-flex u-ai-center u-gap-8">
                            <i class="fas fa-th u-primary"></i> <?php echo htmlspecialchars(t('my_phone.always_show_keypad_label', 'Always show header keypad')); ?>
                            <?php echo uiHint(t('my_phone.always_show_keypad_desc', 'Keeps the keypad button always visible in the header phone bar so you can dial numbers with your mouse.')); ?>
                        </span>
                        <input class="u-w-20 u-h-20 u-pointer u-flex-shrink-0" type="checkbox" name="always_show_keypad" value="1" <?php echo $alwaysShowKeypad ? 'checked' : ''; ?>>
                    </label>
                </div>

                <!-- Auto-answer (audio / video) -->
                <div class="form-group u-mb-12">
                    <label class="form-label u-fs-13 u-fw-600 u-d-flex u-ai-center u-gap-8 u-mb-6">
                        <i class="fas fa-video u-primary"></i> <?php echo htmlspecialchars(t('my_phone.auto_answer_label', 'Auto-Answer (Audio / Video)')); ?>
                        <?php echo uiHint(t('my_phone.auto_answer_help')); ?>
                    </label>
                    <select name="auto_answer_mode" class="form-control form-control-sm">
                        <option value="off" <?php echo $autoAnswerMode === 'off' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('my_phone.auto_answer_off', 'Off')); ?></option>
                        <option value="audio" <?php echo $autoAnswerMode === 'audio' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('my_phone.auto_answer_audio', 'Auto-answer (Audio only)')); ?></option>
                        <option value="video" <?php echo $autoAnswerMode === 'video' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('my_phone.auto_answer_video', 'Auto-answer with Video')); ?></option>
                    </select>
                </div>
                <div class="form-group u-mb-16">
                    <label class="form-label u-fs-12"><?php echo htmlspecialchars(t('my_phone.auto_answer_allowed_label', 'Allowed Callers (optional)')); ?></label>
                    <input type="text" name="auto_answer_allowed" class="form-control form-control-sm" maxlength="255" value="<?php echo htmlspecialchars($autoAnswerAllowed); ?>" placeholder="<?php echo htmlspecialchars(t('my_phone.auto_answer_allowed_ph', 'e.g. 19000, +905321234567')); ?>">
                </div>

                <?php if (hasModulePermission('my_phone', 'edit')): ?>
                    <div class="form-actions"><button type="submit" class="btn btn-primary">
                        <i class="fas fa-check"></i> <?php echo t('my_phone.btn_save_settings'); ?>
                    </button></div>
                <?php else: ?>
                    <button type="button" class="btn btn-secondary u-w-100 u-r-8 u-fw-700" disabled title="<?php echo t('roles.read_only_badge'); ?>">
                        <i class="fas fa-lock"></i> <?php echo t('roles.read_only_badge'); ?>
                    </button>
                <?php endif; ?>
            </div>

            <!-- Card: phone modes -->
            <div class="card u-p-24 u-r-12">
                <h3 class="u-fs-16 u-fw-700 u-mb-16 u-text-main u-d-flex u-ai-center u-jc-space-between u-gap-8">
                    <span class="u-d-flex u-ai-center u-gap-8"><i class="fas fa-phone-volume u-primary"></i> <?php echo t('my_phone.active_phone_modes'); ?></span>
                    <span class="badge badge-info u-fw-600 u-fs-10"><?php echo count($activeModes); ?> / 4 <?php echo t('my_phone.modes_active'); ?></span>
                </h3>
                        <small class="u-muted u-fs-11 u-mb-12 u-lh-1-4" style="display: block;">
                            <?php echo t('my_phone.phone_modes_desc'); ?>
                        </small>

                        <div class="my-phone-modes-grid">
                            <!-- Web (browser) -->
                            <label class="u-d-flex u-ai-center u-gap-12 u-p-12-12 u-bg-bg-card u-bd-1-solid-border-color u-r-8 u-pointer u-m-0 u-user-select-none">
                                <input class="u-w-17 u-h-17 u-pointer u-accent" type="checkbox" name="phone_modes[]" value="web" <?php echo in_array('web', $activeModes, true) ? 'checked' : ''; ?>>
                                <div class="u-d-flex u-col">
                                    <span class="u-fw-600 u-fs-13 u-text-main u-d-flex u-ai-center u-gap-4">
                                        <i class="fas fa-laptop u-primary u-fs-12"></i> <?php echo t('my_phone.mode_web'); ?>
                                    </span>
                                    <small class="u-muted u-fs-10"><?php echo t('my_phone.mode_web_sub'); ?></small>
                                </div>
                            </label>

                            <!-- Mobil (Uygulama) -->
                            <label class="u-d-flex u-ai-center u-gap-12 u-p-12-12 u-bg-bg-card u-bd-1-solid-border-color u-r-8 u-pointer u-m-0 u-user-select-none">
                                <input class="u-w-17 u-h-17 u-pointer u-accent-color-success" type="checkbox" name="phone_modes[]" value="mobil" <?php echo in_array('mobil', $activeModes, true) ? 'checked' : ''; ?>>
                                <div class="u-d-flex u-col">
                                    <span class="u-fw-600 u-fs-13 u-text-main u-d-flex u-ai-center u-gap-4">
                                        <i class="fas fa-mobile-alt u-success u-fs-12"></i> <?php echo t('my_phone.mode_mobil'); ?>
                                    </span>
                                    <small class="u-muted u-fs-10"><?php echo t('my_phone.mode_mobil_sub'); ?></small>
                                </div>
                            </label>

                            <!-- SIP (desk phone) -->
                            <label class="u-d-flex u-ai-center u-gap-12 u-p-12-12 u-bg-bg-card u-bd-1-solid-border-color u-r-8 u-pointer u-m-0 u-user-select-none">
                                <input class="u-w-17 u-h-17 u-pointer u-accent-color-secondary" type="checkbox" name="phone_modes[]" value="sip" <?php echo in_array('sip', $activeModes, true) ? 'checked' : ''; ?>>
                                <div class="u-d-flex u-col">
                                    <span class="u-fw-600 u-fs-13 u-text-main u-d-flex u-ai-center u-gap-4">
                                        <i class="fas fa-phone-alt u-c-secondary u-fs-12"></i> <?php echo t('my_phone.mode_sip_desk'); ?>
                                    </span>
                                    <small class="u-muted u-fs-10"><?php echo t('my_phone.mode_sip_sub'); ?></small>
                                </div>
                            </label>

                            <!-- Video -->
                            <label class="u-d-flex u-ai-center u-gap-12 u-p-12-12 u-bg-bg-card u-bd-1-solid-border-color u-r-8 u-pointer u-m-0 u-user-select-none">
                                <input class="u-w-17 u-h-17 u-pointer u-accent-color-8b5cf6" type="checkbox" name="phone_modes[]" value="video" <?php echo in_array('video', $activeModes, true) ? 'checked' : ''; ?>>
                                <div class="u-d-flex u-col">
                                    <span class="u-fw-600 u-fs-13 u-text-main u-d-flex u-ai-center u-gap-4">
                                        <i class="fas fa-video u-c-8b5cf6 u-fs-12"></i> <?php echo t('my_phone.mode_video'); ?>
                                    </span>
                                    <small class="u-muted u-fs-10"><?php echo t('my_phone.mode_video_sub'); ?></small>
                                </div>
                            </label>
                        </div>
                <div class="u-mt-18"></div>
                    <?php if (hasModulePermission('my_phone', 'edit')): ?>
                        <div class="form-actions"><button type="submit" class="btn btn-primary">
                            <i class="fas fa-check"></i> <?php echo t('my_phone.btn_save_settings'); ?>
                        </button></div>
                    <?php else: ?>
                        <button type="button" class="btn btn-secondary u-w-100 u-r-8 u-fw-700" disabled title="<?php echo t('roles.read_only_badge'); ?>">
                            <i class="fas fa-lock"></i> <?php echo t('roles.read_only_badge'); ?>
                        </button>
                    <?php endif; ?>
            </div>

            <!-- Card: forwarding -->
            <div class="card u-p-24 u-r-12">
                    <!-- Call forwarding options (always, when busy, on no answer) -->
                    <div class="u-mb-20">
                        <div class="u-d-flex u-ai-center u-jc-space-between u-mb-14">
                            <div class="u-fw-700 u-fs-16 u-text-main u-d-flex u-ai-center u-gap-8">
                                <i class="fas fa-share u-warning"></i> <?php echo t('my_phone.cf_card_title'); ?>
                            </div>
                            <?php
                                $hasActiveCf = !empty($cfNum) || !empty($cfBusyNum) || !empty($cfNoAnsNum);
                            ?>
                            <span class="badge <?php echo $hasActiveCf ? 'badge-warning' : 'badge-secondary'; ?> u-fs-10-5 u-fw-600">
                                <i class="fas <?php echo $hasActiveCf ? 'fa-check-circle' : 'fa-ban'; ?>"></i>
                                <?php echo $hasActiveCf ? t('my_phone.cf_status_active') : t('my_phone.cf_status_disabled'); ?>
                            </span>
                        </div>

                        <!-- 1. Always forward (unconditional) -->
                        <div class="form-group u-mb-14">
                            <label class="form-label u-fs-11-5 u-fw-600 u-d-flex u-ai-center u-jc-space-between u-mb-4">
                                <span><i class="fas fa-forward u-warning u-mr-4"></i> <?php echo t('my_phone.cf_always_label'); ?></span>
                                <?php if (!empty($cfNum)): ?>
                                    <span class="badge badge-warning u-fs-10 u-p-2-8"><i class="fas fa-check"></i> <?php echo t('my_phone.active'); ?></span>
                                <?php endif; ?>
                            </label>
                            <input type="text" name="call_forward_number" value="<?php echo htmlspecialchars($cfNum); ?>" class="form-control form-control-sm u-fs-12-5" placeholder="<?php echo t('my_phone.cf_placeholder_internal_external'); ?>">
                            <small class="u-muted u-fs-11 u-mt-2" style="display: block;">
                                <?php echo t('my_phone.cf_always_help'); ?>
                            </small>
                        </div>

                        <!-- 2. Forward when busy -->
                        <div class="form-group u-mb-14">
                            <label class="form-label u-fs-11-5 u-fw-600 u-d-flex u-ai-center u-jc-space-between u-mb-4">
                                <span><i class="fas fa-phone-slash u-danger u-mr-4"></i> <?php echo t('my_phone.cf_busy_label'); ?></span>
                                <?php if (!empty($cfBusyNum)): ?>
                                    <span class="badge badge-info u-fs-10 u-p-2-8"><i class="fas fa-check"></i> <?php echo t('my_phone.active'); ?></span>
                                <?php endif; ?>
                            </label>
                            <input type="text" name="cf_busy_number" value="<?php echo htmlspecialchars($cfBusyNum); ?>" class="form-control form-control-sm u-fs-12-5" placeholder="<?php echo t('my_phone.cf_placeholder_internal_external'); ?>">
                            <small class="u-muted u-fs-11 u-mt-2" style="display: block;">
                                <?php echo t('my_phone.cf_busy_help'); ?>
                            </small>
                        </div>

                        <!-- 3. Forward on no answer -->
                        <div class="form-group u-mb-0">
                            <label class="form-label u-fs-11-5 u-fw-600 u-d-flex u-ai-center u-jc-space-between u-mb-4">
                                <span><i class="fas fa-phone-volume u-c-info u-mr-4"></i> <?php echo t('my_phone.cf_noanswer_label'); ?></span>
                                <?php if (!empty($cfNoAnsNum)): ?>
                                    <span class="badge badge-info u-fs-10 u-p-2-8"><i class="fas fa-check"></i> <?php echo t('my_phone.active'); ?></span>
                                <?php endif; ?>
                            </label>
                            <div class="u-flex-gap">
                                <input type="text" name="cf_noanswer_number" value="<?php echo htmlspecialchars($cfNoAnsNum); ?>" class="form-control form-control-sm u-fs-12-5 u-flex-1" placeholder="<?php echo t('my_phone.cf_placeholder_internal_external'); ?>">
                                <select name="cf_noanswer_timeout" class="form-control form-control-sm u-w-90 u-fs-12" title="<?php echo t('my_phone.cf_timeout_title'); ?>">
                                    <option value="10" <?php echo $cfTimeout === 10 ? 'selected' : ''; ?>>10 <?php echo t('my_phone.sec'); ?></option>
                                    <option value="15" <?php echo $cfTimeout === 15 ? 'selected' : ''; ?>>15 <?php echo t('my_phone.sec'); ?></option>
                                    <option value="20" <?php echo $cfTimeout === 20 ? 'selected' : ''; ?>>20 <?php echo t('my_phone.sec'); ?></option>
                                    <option value="25" <?php echo $cfTimeout === 25 ? 'selected' : ''; ?>>25 <?php echo t('my_phone.sec'); ?></option>
                                    <option value="30" <?php echo $cfTimeout === 30 ? 'selected' : ''; ?>>30 <?php echo t('my_phone.sec'); ?></option>
                                    <option value="45" <?php echo $cfTimeout === 45 ? 'selected' : ''; ?>>45 <?php echo t('my_phone.sec'); ?></option>
                                </select>
                            </div>
                            <small class="u-muted u-fs-11 u-mt-2" style="display: block;">
                                <?php echo t('my_phone.cf_noanswer_help'); ?>
                            </small>
                        </div>

                        <!-- 4. Follow Me -->
                        <?php $fmMode = ($details['followme_mode'] ?? '') === 'parallel' ? 'parallel' : 'sequential'; $fmRing = (int) ($details['followme_ring_time'] ?? 20); ?>
                        <div class="form-group u-mb-0 u-mt-10">
                            <label class="form-label u-fs-11-5 u-fw-600 u-d-flex u-ai-center u-jc-space-between u-mb-4">
                                <span><i class="fas fa-people-arrows u-primary u-mr-4"></i> <?php echo t('extensions.followme_title'); ?></span>
                                <?php if (!empty($details['followme_numbers'])): ?>
                                    <span class="badge badge-info u-fs-10 u-p-2-8"><i class="fas fa-check"></i> <?php echo t('my_phone.active'); ?></span>
                                <?php endif; ?>
                            </label>
                            <input type="text" name="followme_numbers" value="<?php echo htmlspecialchars(str_replace(',', ', ', (string) ($details['followme_numbers'] ?? ''))); ?>" class="form-control form-control-sm u-fs-12-5" placeholder="05321234567, 1005">
                            <div class="u-flex-gap u-mt-6">
                                <select name="followme_mode" class="form-control form-control-sm u-fs-12 u-flex-1">
                                    <option value="sequential" <?php echo $fmMode === 'sequential' ? 'selected' : ''; ?>><?php echo t('extensions.followme_sequential'); ?></option>
                                    <option value="parallel" <?php echo $fmMode === 'parallel' ? 'selected' : ''; ?>><?php echo t('extensions.followme_parallel'); ?></option>
                                </select>
                                <select name="followme_ring_time" class="form-control form-control-sm u-w-90 u-fs-12" title="<?php echo t('extensions.followme_ring_time'); ?>">
                                    <?php foreach ([10, 15, 20, 25, 30, 45] as $s): ?>
                                        <option value="<?php echo $s; ?>" <?php echo $fmRing === $s ? 'selected' : ''; ?>><?php echo $s; ?> <?php echo t('my_phone.sec'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <label class="u-d-inline-flex u-ai-center u-gap-6 u-fs-11 u-pointer u-mt-6">
                                <input type="hidden" name="followme_confirm" value="0">
                                <input type="checkbox" name="followme_confirm" value="1" class="u-accent" <?php echo !isset($details['followme_confirm']) || !empty($details['followme_confirm']) ? 'checked' : ''; ?>>
                                <span><?php echo t('extensions.followme_confirm'); ?></span>
                            </label>
                            <small class="u-muted u-fs-11 u-mt-2" style="display: block;">
                                <?php echo t('extensions.followme_numbers_help'); ?>
                            </small>
                        </div>
                    </div>

                    <?php if (hasModulePermission('my_phone', 'edit')): ?>
                        <div class="form-actions"><button type="submit" class="btn btn-primary">
                            <i class="fas fa-check"></i> <?php echo t('my_phone.btn_save_settings'); ?>
                        </button></div>
                    <?php else: ?>
                        <button type="button" class="btn btn-secondary u-w-100 u-r-8 u-fw-700" disabled title="<?php echo t('roles.read_only_badge'); ?>">
                            <i class="fas fa-lock"></i> <?php echo t('roles.read_only_badge'); ?>
                        </button>
                    <?php endif; ?>
            </div>

            </form>

        </div>

        <!-- TAB 2: PHONE & DEVICE SETTINGS (wide 3-column grid) -->
        <div id="tab-pane-settings" class="my-phone-settings-grid" data-tab-pane="settings"<?php echo $currentTab === 'settings' ? '' : ' hidden'; ?>>
            
            <!-- Card 2: WebRTC device & ring tone settings -->
            <div class="card u-p-24 u-r-12">
                <h3 class="u-fs-16 u-fw-700 u-mb-20 u-text-main u-d-flex u-ai-center u-gap-8">
                    <i class="fas fa-headphones u-primary"></i> <?php echo t('my_phone.device_settings'); ?>
                </h3>

                <!-- Mikrofon -->
                <div class="form-group u-mb-16">
                    <label class="form-label u-fw-600 u-fs-12">
                        <i class="fas fa-microphone"></i> <?php echo t('phone_settings.field_mic'); ?>
                    </label>
                    <select id="my_phone_mic_select" class="form-control u-fs-12-5" onchange="savePhoneMicDevice(this.value)">
                        <option value="default"><?php echo t('my_phone.system_default'); ?></option>
                    </select>
                </div>

                <!-- Speaker -->
                <div class="form-group u-mb-16">
                    <label class="form-label u-fw-600 u-fs-12">
                        <i class="fas fa-volume-up"></i> <?php echo t('phone_settings.field_speaker'); ?>
                    </label>
                    <div class="u-flex-gap">
                        <select id="my_phone_speaker_select" class="form-control u-flex-1 u-fs-12-5" onchange="savePhoneSpeakerDevice(this.value)">
                            <option value="default"><?php echo t('my_phone.system_default'); ?></option>
                        </select>
                        <button type="button" class="btn btn-icon btn-secondary" onclick="testPhoneSpeaker()" title="<?php echo t('phone_settings.test_sound_tooltip'); ?>">
                            <i class="fas fa-play"></i>
                        </button>
                    </div>
                </div>

                <!-- Ringtone device -->
                <div class="form-group" id="my_phone_ringer_select_wrapper">
                    <label class="form-label u-fs-12 u-fw-600">
                        <i class="fas fa-bell"></i> <?php echo t('phone_settings.field_ringer'); ?>
                    </label>
                    <div class="u-flex-gap">
                        <select id="my_phone_ringer_select" class="form-control u-flex-1 u-fs-12-5" onchange="savePhoneRingerDevice(this.value)">
                            <option value=""><?php echo t('phone_settings.ringer_same_as_speaker'); ?></option>
                        </select>
                        <button type="button" class="btn btn-icon btn-secondary" onclick="testPhoneRinger()" title="<?php echo t('phone_settings.test_sound_tooltip'); ?>">
                            <i class="fas fa-play"></i>
                        </button>
                    </div>
                    <small class="u-muted u-fs-11"><?php echo t('phone_settings.ringer_help'); ?></small>
                </div>

                <!-- Ringtone volume -->
                <div class="form-group u-mb-0">
                    <label class="form-label u-fs-12 u-fw-600 u-d-flex u-jc-space-between">
                        <span><i class="fas fa-bell"></i> <?php echo t('phone_settings.field_ring_volume'); ?></span>
                        <span id="my-phone-vol-label" class="u-primary u-fw-700">100%</span>
                    </label>
                    <input type="range" id="my_phone_ring_slider" min="0" max="100" value="100" class="u-w-100 u-pointer" oninput="updateVolSlider(this.value)">
                </div>
            </div>

            <!-- Card 3: desk IP phone registration details (credentials) -->
            <?php
            $displaySipHost = (string) ($displaySipHost ?? '127.0.0.1');
            $displaySipPort = (string) ($displaySipPort ?? '5060 (UDP/TCP)');
            ?>
            <div class="card u-p-24 u-r-12">
                <h3 class="u-fs-16 u-fw-700 u-mb-20 u-text-main u-d-flex u-ai-center u-gap-8">
                    <i class="fas fa-key u-primary"></i> <?php echo t('my_phone.sip_credentials_title'); ?>
                </h3>
                <div class="u-fs-13 u-bg-bg-input u-p-16 u-r-12 u-bd-1-solid-border-color u-d-flex u-col u-gap-12">
                    <div class="u-d-flex u-jc-space-between">
                        <span class="u-muted"><?php echo t('my_phone.sip_server'); ?>:</span>
                        <strong class="u-mono"><?php echo htmlspecialchars($displaySipHost); ?></strong>
                    </div>
                    <div class="u-d-flex u-jc-space-between">
                        <span class="u-muted"><?php echo t('my_phone.sip_port'); ?>:</span>
                        <strong class="u-mono"><?php echo htmlspecialchars($displaySipPort); ?></strong>
                    </div>
                    <div class="u-d-flex u-jc-space-between">
                        <span class="u-muted"><?php echo t('my_phone.sip_username'); ?>:</span>
                        <strong class="u-mono u-primary"><?php echo htmlspecialchars($ext); ?></strong>
                    </div>
                    <div class="u-flex-between">
                        <span class="u-muted"><?php echo t('my_phone.sip_password'); ?>:</span>
                        <div class="u-d-flex u-ai-center u-gap-6">
                            <input class="u-bg-transparent u-bd-none u-mono u-w-110 u-ta-right u-text-main" type="password" id="my_phone_sip_pass_val" value="<?php echo htmlspecialchars($details['sip_password'] ?? ''); ?>" readonly />
                            <button type="button" class="btn btn-icon btn-xs btn-ghost" onclick="toggleSipPassVisibility()" title="<?php echo t('my_phone.show_hide'); ?>">
                                <i class="fas fa-eye" id="my_phone_pass_eye"></i>
                            </button>
                            <button type="button" class="btn btn-icon btn-xs btn-ghost" onclick="copySipPassword()" title="<?php echo t('common.copy'); ?>">
                                <i class="fas fa-copy"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card 4: mobile app & device information -->
            <div class="card u-p-24 u-r-12">
                <h3 class="u-fs-16 u-fw-700 u-mb-20 u-text-main u-d-flex u-ai-center u-jc-space-between u-wrap u-gap-8">
                    <span class="u-flex-center">
                        <i class="fas fa-mobile-alt u-primary"></i> <?php echo t('my_phone.mobile_app_info'); ?>
                    </span>
                    <div class="u-flex-center u-gap-8 u-wrap">
                        <a href="<?php echo htmlspecialchars(IOS_APP_STORE_URL); ?>" target="_blank" rel="noopener" class="btn btn-xs btn-secondary">
                            <i class="fab fa-apple"></i> <?php echo t('common.get_on_app_store'); ?>
                        </a>
                        <a href="<?php echo htmlspecialchars(ANDROID_PLAY_URL); ?>" target="_blank" rel="noopener" class="btn btn-xs btn-primary">
                            <i class="fab fa-google-play"></i> <?php echo t('common.get_on_google_play'); ?>
                        </a>
                    </div>
                </h3>

                <!-- QR code quick mobile sign-in intro box -->
                <div class="u-bg-linear-gradient-135deg-rgba-37-99-235-0-06-rgba-16-185-129-0-06 u-bd-1-dashed-rgba-37-99-235-0-28 u-r-12 u-p-16-16 u-mb-16 u-d-flex u-ai-center u-jc-space-between u-gap-12 u-wrap">
                    <div class="u-d-flex u-ai-center u-gap-12">
                        <div class="u-w-38 u-h-38 u-r-8 u-bg-rgba-37-99-235-0-12 u-d-flex u-ai-center u-jc-center u-primary u-fs-18">
                            <i class="fas fa-qrcode"></i>
                        </div>
                        <div>
                            <div class="u-fw-700 u-fs-13 u-text-main"><?php echo t('my_phone.quick_mobile_login'); ?></div>
                            <div class="u-fs-11-5 u-muted"><?php echo t('my_phone.quick_mobile_login_desc'); ?></div>
                        </div>
                    </div>
                    <button type="button" class="btn btn-sm btn-primary u-fw-600 u-d-inline-flex u-ai-center u-gap-8" onclick="openQrLoginModal()">
                        <i class="fas fa-qrcode"></i> <?php echo t('my_phone.show_qr'); ?>
                    </button>
                </div>

                <?php if (empty($mobileDevices)): ?>
                    <div class="u-fs-13 u-bg-bg-input u-p-16 u-r-12 u-bd-1-solid-border-color u-muted u-ta-center">
                        <i class="fas fa-mobile-alt u-fs-24 u-mb-8 u-opacity-0-5" style="display: block;"></i>
                        <?php echo t('my_phone.no_device'); ?><br>
                        <?php echo t('my_phone.no_device_desc'); ?>
                    </div>
                <?php else: ?>
                    <div class="u-d-flex u-col u-gap-12">
                        <?php foreach ($mobileDevices as $md): ?>
                            <?php $isIosDevice = strtolower((string) ($md['platform'] ?? '')) === 'ios'; ?>
                            <div class="u-fs-13 u-bg-bg-input u-p-16-16 u-r-12 u-bd-1-solid-border-color u-d-flex u-col u-gap-8">
                                <div class="u-flex-between u-gap-8">
                                    <strong class="u-fs-13 u-text-main">
                                        <i class="<?php echo $isIosDevice ? 'fab fa-apple' : 'fab fa-android u-c-3ddc84'; ?> u-mr-6"></i>
                                        <?php echo htmlspecialchars($md['device_name'] ?: ($isIosDevice ? 'iPhone' : 'Android')); ?>
                                    </strong>
                                    <div class="u-d-flex u-ai-center u-gap-8">
                                        <span class="badge badge-success u-fs-10 u-p-4-8">
                                            v<?php echo htmlspecialchars($md['app_version'] ?: '1.0'); ?>
                                        </span>
                                        <?php if (hasModulePermission('my_phone', 'edit')): ?>
                                        <form method="POST" action="/my-phone" class="u-m-0">
                                            <input type="hidden" name="action" value="remove_mobile_device">
                                            <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                                            <input type="hidden" name="device_id" value="<?php echo (int) $md['id']; ?>">
                                            <button type="submit" class="btn btn-danger btn-icon btn-compact-icon"
                                                data-tip="<?php echo htmlspecialchars(t('common.delete')); ?>"
                                                aria-label="<?php echo htmlspecialchars(t('common.delete')); ?>">
                                                <i class="fas fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="u-d-flex u-jc-space-between u-muted u-fs-11-5">
                                    <span><?php echo t('my_phone.platform'); ?>:</span>
                                    <span><?php echo $isIosDevice ? 'iOS' : htmlspecialchars(ucfirst((string) ($md['platform'] ?: 'android'))); ?></span>
                                </div>
                                <div class="u-d-flex u-jc-space-between u-muted u-fs-11-5">
                                    <span><?php echo t('my_phone.last_sync'); ?>:</span>
                                    <span><?php echo htmlspecialchars($md['updated_at']); ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!$isFaxUser): ?>
            <!-- Card 5: Voicemail Settings (inline) -->
            <div class="card u-p-24 u-r-12">
                <form method="POST" action="/my-phone">
                    <input type="hidden" name="action" value="save_voicemail">
                    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                    <div class="u-flex-between u-mb-20 u-wrap u-gap-8">
                        <h3 class="u-fs-16 u-fw-700 u-m-0 u-text-main u-d-flex u-ai-center u-gap-8">
                            <i class="fas fa-voicemail u-primary" aria-hidden="true"></i> <?php echo t('my_phone.vm_settings_title'); ?>
                        </h3>
                        <label class="u-flex-center u-fs-12 u-gap-6 u-pointer u-m-0">
                            <input type="checkbox" name="voicemail_enabled" value="1" <?php echo $vmEnabled ? 'checked' : ''; ?> class="u-accent">
                            <span class="u-fw-600"><?php echo t('my_phone.enabled'); ?></span>
                        </label>
                    </div>
                    <div class="my-phone-vm-grid">
                        <div class="form-group u-mb-0">
                            <label class="form-label u-fs-11 u-mb-4"><?php echo t('my_phone.vm_pin'); ?></label>
                            <input type="password" name="voicemail_pin" value="" autocomplete="new-password" inputmode="numeric" class="form-control form-control-sm u-fs-12" placeholder="<?php echo t('my_phone.vm_pin_keep'); ?>">
                        </div>
                        <div class="form-group u-mb-0">
                            <label class="form-label u-fs-11 u-mb-4"><?php echo t('my_phone.vm_email'); ?></label>
                            <input type="email" name="voicemail_email" value="<?php echo htmlspecialchars($vmEmail); ?>" class="form-control form-control-sm u-fs-12" placeholder="<?php echo htmlspecialchars($vmAccountEmail !== '' ? $vmAccountEmail : t('my_phone.email_placeholder')); ?>">
                            <small class="u-fs-11 u-muted"><?php echo t('my_phone.vm_email_help'); ?></small>
                        </div>
                    </div>
                    <div class="my-phone-vm-grid u-fs-12 u-mt-12">
                        <div class="u-d-flex u-col u-gap-6">
                            <div class="u-fw-700 u-fs-11"><?php echo t('my_phone.vm_notify_title'); ?></div>
                            <label class="u-flex-center u-gap-8 u-pointer u-m-0">
                                <input type="checkbox" name="voicemail_email_notify" value="1" <?php echo $vmNotify ? 'checked' : ''; ?> class="u-accent">
                                <span><?php echo t('my_phone.vm_email_notify'); ?></span>
                            </label>
                            <label class="u-flex-center u-gap-8 u-pointer u-m-0">
                                <input type="checkbox" name="voicemail_attach_audio" value="1" <?php echo $vmAttach ? 'checked' : ''; ?> class="u-accent">
                                <span><?php echo t('my_phone.vm_attach'); ?></span>
                            </label>
                        </div>
                        <div class="u-d-flex u-col u-gap-6">
                            <div class="u-fw-700 u-fs-11"><?php echo t('my_phone.vm_forward_title'); ?></div>
                            <label class="u-flex-center u-gap-8 u-pointer u-m-0">
                                <input type="checkbox" name="vm_on_noanswer" value="1" <?php echo $vmNa ? 'checked' : ''; ?> class="u-accent">
                                <span><?php echo t('my_phone.vm_on_noanswer'); ?></span>
                            </label>
                            <label class="u-flex-center u-gap-8 u-pointer u-m-0">
                                <input type="checkbox" name="vm_on_busy" value="1" <?php echo $vmBusy ? 'checked' : ''; ?> class="u-accent">
                                <span><?php echo t('my_phone.vm_on_busy'); ?></span>
                            </label>
                            <label class="u-flex-center u-gap-8 u-pointer u-m-0">
                                <input type="checkbox" name="vm_on_unavail" value="1" <?php echo $vmUnavail ? 'checked' : ''; ?> class="u-accent">
                                <span><?php echo t('my_phone.vm_on_unavail'); ?></span>
                            </label>
                            <label class="u-flex-center u-gap-8 u-pointer u-m-0">
                                <input type="checkbox" name="vm_always" value="1" <?php echo $vmAlways ? 'checked' : ''; ?> class="u-accent">
                                <span><?php echo t('my_phone.vm_always'); ?></span>
                            </label>
                        </div>
                    </div>
                    <?php if (hasModulePermission('my_phone', 'edit')): ?>
                        <div class="u-mt-16 u-d-flex u-jc-flex-end">
                            <button type="submit" class="btn btn-primary btn-sm">
                                <i class="fas fa-check" aria-hidden="true"></i> <?php echo t('my_phone.btn_save_settings'); ?>
                            </button>
                        </div>
                    <?php endif; ?>
                </form>
            </div>
            <?php endif; ?>

        </div>
    <?php endif; ?>

        <!-- TAB: PERSONAL THEME & LAYOUT -->
        <?php
        $mpThemes = LayoutThemeService::availableThemes();
        $mpUserPrefs = LayoutThemeService::userPrefs();
        $mpHasPersonalPrefs = LayoutThemeService::hasPersonalAppearancePrefs();
        $mpThemeId = LayoutThemeService::activeThemeId();
        $mpIconPref = (string) ($mpUserPrefs['ui_icon_style'] ?? getSystemSetting('ui_icon_style', 'theme'));
        $mpMenuPref = (string) ($mpUserPrefs['ui_menu_display'] ?? getSystemSetting('ui_menu_display', 'theme'));
        $mpAvatarPref = (string) ($mpUserPrefs['ui_avatar_mode'] ?? getSystemSetting('ui_avatar_mode', 'initials'));
        $mpEffectiveSlots = LayoutThemeService::resolvedSlots();
        $mpSlotGroups = [
            t('brand_settings.slot_group_header', 'Header') => [
                'header-top'    => t('brand_settings.slot_header_top', 'Header Top'),
                'header-1'      => t('brand_settings.slot_header_1', 'Header Left'),
                'header-2'      => t('brand_settings.slot_header_2', 'Header Center'),
                'header-3'      => t('brand_settings.slot_header_3', 'Header Right'),
                'header-bottom' => t('brand_settings.slot_header_bottom', 'Header Bottom'),
            ],
            t('brand_settings.slot_group_left', 'Left Sidebar') => [
                'left-top'    => t('brand_settings.slot_left_top', 'Left Top'),
                'left-mid'    => t('brand_settings.slot_left_mid', 'Left Middle'),
                'left-bottom' => t('brand_settings.slot_left_bottom', 'Left Bottom'),
            ],
            t('brand_settings.slot_group_right', 'Right Sidebar') => [
                'right-top'    => t('brand_settings.slot_right_top', 'Right Top'),
                'right-mid'    => t('brand_settings.slot_right_mid', 'Right Middle'),
                'right-bottom' => t('brand_settings.slot_right_bottom', 'Right Bottom'),
            ],
            t('brand_settings.slot_group_footer', 'Footer') => [
                'footer-top'    => t('brand_settings.slot_footer_top', 'Footer Top'),
                'footer-1'      => t('brand_settings.slot_footer_1', 'Footer Left'),
                'footer-2'      => t('brand_settings.slot_footer_2', 'Footer Center'),
                'footer-3'      => t('brand_settings.slot_footer_3', 'Footer Right'),
                'footer-bottom' => t('brand_settings.slot_footer_bottom', 'Footer Bottom'),
            ],
        ];
        $mpThemePresets = [];
        foreach ($mpThemes as $tid => $tdata) {
            $map = [];
            foreach (array_keys(LayoutThemeService::WIDGETS) as $wid) {
                $map[$wid] = LayoutThemeService::findWidgetSlot($tdata['slots'], $wid) ?? 'hidden';
            }
            $mpThemePresets[$tid] = $map;
        }
        $mpUser = $user ?? getCurrentUser() ?: [];
        $mpUserId = (int) ($mpUser['id'] ?? $_SESSION['user_id'] ?? 0);
        $mpAvatarUrl = $mpUserId > 0 ? LayoutThemeService::userAvatarUrl($mpUserId) : null;
        $mpCsrfToken = getCSRFToken();
        ?>
        <div id="tab-pane-appearance" class="card" data-tab-pane="appearance"<?php echo $currentTab === 'appearance' ? '' : ' hidden'; ?>>
            <div class="u-p-20 u-border-bottom-1-solid-border-color u-d-flex u-ai-center u-jc-space-between u-gap-16 u-wrap">
                <div class="u-d-flex u-ai-center u-gap-14">
                    <?php if (!empty($mpAvatarUrl)): ?>
                        <img src="<?php echo htmlspecialchars($mpAvatarUrl, ENT_QUOTES); ?>" alt="" class="mp-avatar-preview">
                    <?php else: ?>
                        <div class="mp-avatar-fallback">
                            <?php echo LayoutThemeService::renderUserAvatarHtml($mpUser); ?>
                        </div>
                    <?php endif; ?>
                    <div>
                        <div class="u-fs-14 u-fw-700 u-d-flex u-ai-center u-gap-6">
                            <i class="fas fa-user-circle u-primary" aria-hidden="true"></i>
                            <?php echo htmlspecialchars(t('security.avatar_title', 'Profile Photo')); ?>
                            <?php echo uiHint(t('security.avatar_hint', 'PNG, JPG, GIF or WebP up to 2 MB. Automatically cropped to 256×256.')); ?>
                        </div>
                        <div class="u-muted u-fs-12">
                            <?php echo htmlspecialchars((string) ($mpUser['full_name'] ?? $mpUser['username'] ?? '')); ?>
                            <?php if (!empty($mpUser['extension'])): ?> · <?php echo htmlspecialchars((string) $mpUser['extension']); ?><?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="table-actions-cell">
                    <form method="POST" action="/my-phone" enctype="multipart/form-data" data-no-spa="true" class="u-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($mpCsrfToken, ENT_QUOTES); ?>">
                        <input type="hidden" name="action" value="upload_avatar">
                        <input type="file" id="myPhoneAvatarInput" name="avatar" accept="image/png,image/jpeg,image/gif,image/webp" hidden onchange="if(this.files && this.files.length) this.form.submit();">
                        <button type="button" class="btn btn-primary btn-sm btn-icon btn-compact-icon" onclick="var i=document.getElementById('myPhoneAvatarInput'); if(i){i.value=''; i.click();}" data-tip="<?php echo htmlspecialchars(t('security.btn_upload_avatar', 'Upload Photo'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('security.btn_upload_avatar', 'Upload Photo'), ENT_QUOTES); ?>">
                            <i class="fas fa-upload" aria-hidden="true"></i>
                        </button>
                    </form>
                    <?php if (!empty($mpAvatarUrl)): ?>
                        <form method="POST" action="/my-phone" data-no-spa="true" class="u-inline" onsubmit="return confirm(<?php echo jsArg(t('security.confirm_remove_avatar', 'Remove your profile photo?')); ?>);">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($mpCsrfToken, ENT_QUOTES); ?>">
                            <input type="hidden" name="action" value="remove_avatar">
                            <button type="submit" class="btn btn-danger btn-sm btn-icon btn-compact-icon" data-tip="<?php echo htmlspecialchars(t('security.btn_remove_avatar', 'Remove Photo'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('security.btn_remove_avatar', 'Remove Photo'), ENT_QUOTES); ?>">
                                <i class="fas fa-trash" aria-hidden="true"></i>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <form method="POST" action="/my-phone" data-no-spa="true" class="u-p-24">
                <input type="hidden" name="action" value="save_appearance">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($mpCsrfToken, ENT_QUOTES); ?>">

                <div class="u-d-grid u-gtc-1fr-1fr u-gap-24">
                    <div class="form-group">
                        <label class="form-label" for="mp_ui_theme_select">
                            <i class="fas fa-swatchbook"></i> <?php echo htmlspecialchars(t('brand_settings.layout_theme', 'Portal Theme & Icons')); ?>
                            <?php echo uiHint(t('brand_settings.layout_theme_help', 'Classic keeps the default AiPBX layout. Minimal is a clean monochrome topbar theme.')); ?>
                        </label>
                        <div class="u-d-flex u-gap-10 u-wrap">
                            <select name="ui_theme" id="mp_ui_theme_select" class="form-control u-flex-1 u-minw-140" onchange="mpApplyThemePresetToSlots(this.value)">
                                <?php foreach ($mpThemes as $tid => $tdata): ?>
                                    <option value="<?php echo htmlspecialchars($tid); ?>" <?php echo $mpThemeId === $tid ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($tdata['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <select name="ui_icon_style" id="mp_ui_icon_style_select" class="form-control u-flex-1 u-minw-140">
                                <option value="theme" <?php echo $mpIconPref === 'theme' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_icon_theme', 'Icons: Theme default')); ?></option>
                                <option value="color" <?php echo $mpIconPref === 'color' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_icon_color', 'Icons: Multicolor')); ?></option>
                                <option value="monochrome" <?php echo $mpIconPref === 'monochrome' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_icon_mono', 'Icons: Monochrome')); ?></option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="mp_ui_menu_display_select">
                            <i class="fas fa-sliders-h"></i> <?php echo htmlspecialchars(t('brand_settings.layout_style_label', 'Menu Display & Avatar')); ?>
                            <?php echo uiHint(t('brand_settings.layout_style_help', "Minimal uses icon-only menus by default. Gravatar loads the photo from each user's email on gravatar.com.")); ?>
                        </label>
                        <div class="u-d-flex u-gap-10 u-wrap">
                            <select name="ui_menu_display" id="mp_ui_menu_display_select" class="form-control u-flex-1 u-minw-160">
                                <option value="theme" <?php echo $mpMenuPref === 'theme' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_menu_theme', 'Menu: Theme default')); ?></option>
                                <option value="both" <?php echo $mpMenuPref === 'both' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_menu_both', 'Menu: Icon + Text')); ?></option>
                                <option value="icon_only" <?php echo $mpMenuPref === 'icon_only' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_menu_icon', 'Menu: Icon only')); ?></option>
                                <option value="text_only" <?php echo $mpMenuPref === 'text_only' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_menu_text', 'Menu: Text only')); ?></option>
                            </select>
                            <select name="ui_avatar_mode" id="mp_ui_avatar_mode_select" class="form-control u-flex-1 u-minw-140">
                                <option value="initials" <?php echo $mpAvatarPref === 'initials' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_avatar_initials', 'Avatar: Initials')); ?></option>
                                <option value="gravatar" <?php echo $mpAvatarPref === 'gravatar' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_avatar_gravatar', 'Avatar: Gravatar')); ?></option>
                                <option value="icon" <?php echo $mpAvatarPref === 'icon' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_avatar_icon', 'Avatar: Classic icon')); ?></option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="u-mt-20">
                    <div class="u-d-flex u-ai-center u-jc-space-between u-mb-10 u-gap-10 u-wrap">
                        <label class="form-label u-m-0">
                            <i class="fas fa-th-large"></i> <?php echo htmlspecialchars(t('brand_settings.layout_slots_title', 'Module Slot Placement')); ?>
                            <?php echo uiHint(t('brand_settings.layout_slots_help', 'Place each module in any Header, Left, Right, or Footer slot. The center Content area is always fixed.')); ?>
                        </label>
                        <button type="button" class="btn btn-xs btn-secondary btn-icon btn-compact-icon" onclick="mpApplyThemePresetToSlots(document.getElementById('mp_ui_theme_select').value)" data-tip="<?php echo htmlspecialchars(t('brand_settings.layout_reset_theme', 'Use Theme Defaults'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('brand_settings.layout_reset_theme', 'Use Theme Defaults'), ENT_QUOTES); ?>">
                            <i class="fas fa-undo" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="u-d-grid u-gtc-1fr-1fr u-gap-12">
                        <?php foreach (LayoutThemeService::WIDGETS as $widgetId => $widgetLabel):
                            $currentSlot = LayoutThemeService::findWidgetSlot($mpEffectiveSlots, $widgetId) ?? 'hidden';
                        ?>
                        <div class="u-d-flex u-ai-center u-jc-space-between u-gap-10 u-p-10 u-bg-bg-input u-bd-1-solid-border-color u-r-8">
                            <span class="u-fs-13 u-fw-600"><?php echo htmlspecialchars($widgetLabel); ?></span>
                            <select name="ui_widget_slot[<?php echo htmlspecialchars($widgetId); ?>]" id="mp_ui_slot_<?php echo htmlspecialchars($widgetId); ?>" class="form-control form-control-sm u-maxw-240">
                                <?php foreach ($mpSlotGroups as $groupName => $groupSlots): ?>
                                    <optgroup label="<?php echo htmlspecialchars($groupName); ?>">
                                        <?php foreach ($groupSlots as $slotKey => $slotTitle): ?>
                                            <option value="<?php echo htmlspecialchars($slotKey); ?>" <?php echo $currentSlot === $slotKey ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($slotTitle); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                                <?php if ($widgetId !== 'nav_menu'): ?>
                                    <option value="hidden" <?php echo $currentSlot === 'hidden' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.slot_hidden', 'Hidden')); ?></option>
                                <?php endif; ?>
                            </select>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="form-actions u-mt-20 u-d-flex u-jc-flex-end u-gap-8">
                    <?php if ($mpHasPersonalPrefs): ?>
                    <button type="submit" name="action" value="reset_appearance" class="btn btn-icon btn-secondary" data-tip="<?php echo htmlspecialchars(t('common.reset'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('common.reset'), ENT_QUOTES); ?>">
                        <i class="fas fa-undo" aria-hidden="true"></i>
                    </button>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save"></i> <?php echo htmlspecialchars(t('common.save')); ?>
                    </button>
                </div>
            </form>
        </div>

        <?php if ($ext !== '' && !$isFaxUser): ?>
        <!-- TAB 3: MY VOICEMAIL (voicemail messages) -->
        <div id="tab-pane-voicemail" class="card" data-tab-pane="voicemail"<?php echo $currentTab === 'voicemail' ? '' : ' hidden'; ?>>
            <?php echo uiTableOpen([
                ['label' => '#', 'class' => 'u-w-50'],
                t('my_phone.col_datetime'),
                t('my_phone.col_caller'),
                t('my_phone.col_folder'),
                t('my_phone.col_duration'),
                t('my_phone.col_audio'),
                ['label' => t('common.actions'), 'class' => 'text-right'],
            ], ['body_id' => 'voicemailMessagesList']); ?>
                        <?php if (empty($vmMessages)): ?>
                            <?php echo uiTableEmptyRow(7, t('my_phone.vm_empty'), 'fa-inbox'); ?>
                        <?php else: ?>
                            <?php foreach ($vmMessages as $vm): ?>
                                <tr>
                                    <td><span class="badge badge-secondary"><?php echo htmlspecialchars($vm['number']); ?></span></td>
                                    <td class="u-fw-600"><?php echo htmlspecialchars($vm['origdate']); ?></td>
                                    <td>
                                        <span class="badge badge-info"><i class="fas fa-phone-alt"></i> <?php echo htmlspecialchars($vm['callerid'] ?: t('mail_templates.unknown_caller')); ?></span>
                                        <?php $vmText = ($vm['summary'] ?? '') !== '' ? $vm['summary'] : ($vm['transcript'] ?? ''); ?>
                                        <?php if ($vmText !== ''): ?>
                                            <div class="u-muted u-fs-12 u-mt-4 u-maxw-420 u-white-space-normal" title="<?php echo htmlspecialchars((string) ($vm['transcript'] ?? '')); ?>"><i class="fas fa-quote-left"></i> <?php echo htmlspecialchars(mb_strimwidth($vmText, 0, 160, '…')); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge <?php echo ['INBOX' => 'badge-primary', 'Old' => 'badge-teal', 'Archive' => 'badge-purple'][$vm['folder']] ?? 'badge-teal'; ?>">
                                            <?php echo htmlspecialchars($vm['folder_name']); ?>
                                        </span>
                                    </td>
                                    <td><span class="badge badge-secondary"><?php echo htmlspecialchars($vm['duration_formatted']); ?></span></td>
                                    <td>
                                        <?php if ($vm['has_audio']): ?>
                                            <audio class="u-h-30 u-maxw-220" controls preload="none">
                                                <source src="/api/voicemail.php?action=play&ext=<?php echo urlencode($ext); ?>&folder=<?php echo urlencode($vm['folder']); ?>&msg=<?php echo urlencode($vm['number']); ?>" type="audio/wav">
                                            </audio>
                                        <?php else: ?>
                                            <span class="text-muted u-fs-11"><?php echo t('my_phone.no_audio'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-right">
                                        <div class="u-d-inline-flex u-gap-4">
                                            <?php if ($vm['has_audio']): ?>
                                                <a href="/api/voicemail.php?action=play&ext=<?php echo urlencode($ext); ?>&folder=<?php echo urlencode($vm['folder']); ?>&msg=<?php echo urlencode($vm['number']); ?>&download=1" class="btn btn-icon btn-secondary btn-sm" title="<?php echo t('common.download'); ?>">
                                                    <i class="fas fa-download"></i>
                                                </a>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-icon btn-danger btn-sm" onclick="deleteVoicemailMessage(<?php echo jsArg($vm['id']); ?>)" title="<?php echo t('common.delete'); ?>">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    <?php echo uiTableClose(); ?>
        </div>
        <?php endif; ?>
    </div><!-- /tabbed-page: title, tabs and panes in one card (like Time Plan) -->

<!-- WaveSurfer audio player modal (component shared with the CDR reports) -->
<?php require dirname(__DIR__, 2) . '/cdr_audio_player.php'; ?>

<script>
window.AUTO_ANSWER = <?php echo jsValue([
    'mode' => $autoAnswerMode,
    'allowed' => $autoAnswerAllowed,
]); ?>;
<?php if ($ext !== ''): ?>
window.USER_PHONE_MODES = <?php echo jsValue(array_values($activeModes)); ?>;
if (typeof updateHeaderPhoneModeUI === 'function') updateHeaderPhoneModeUI();
<?php endif; ?>
(function () {
    var btn = document.getElementById('header-idle-keypad-btn');
    if (btn) btn.style.display = <?php echo $alwaysShowKeypad ? "''" : "'none'"; ?>;
})();
window.MP_THEME_SLOT_PRESETS = <?php echo jsValue($mpThemePresets ?? []); ?>;
function mpApplyThemePresetToSlots(themeId) {
    var preset = (window.MP_THEME_SLOT_PRESETS || {})[themeId];
    if (!preset) return;
    Object.keys(preset).forEach(function (wid) {
        var sel = document.getElementById('mp_ui_slot_' + wid);
        if (sel) sel.value = preset[wid];
    });
}
</script>
<script src="<?php echo asset('/assets/js/my_phone.js'); ?>"></script>
