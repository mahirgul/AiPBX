/* Page script of templates/views/asterisk_settings/index.php */

function submitAclUnblock(blockId, ipCidr) {
    var msg = (__('js.acl.confirm_unblock') || 'Unblock IP %s?').replace('%s', String(ipCidr || ''));
    if (!window.confirm(msg)) {
        return;
    }
    var idEl = document.getElementById('acl_unblock_id');
    var form = document.getElementById('acl-unblock-form');
    if (idEl && form) {
        idEl.value = String(blockId || 0);
        form.submit();
    }
}

(function () {
    function syncCodecPriorityList(list) {
        var items = Array.prototype.slice.call(list.querySelectorAll('[data-codec-item]'));
        var rank = 1;
        items.forEach(function (item, idx) {
            var checkbox = item.querySelector('input[type="checkbox"]');
            var enabled = !!(checkbox && checkbox.checked);
            var readOnly = !!(checkbox && checkbox.disabled);
            item.classList.toggle('is-enabled', enabled);

            var rankEl = item.querySelector('[data-codec-rank]');
            if (rankEl) {
                rankEl.textContent = enabled ? String(rank++) : '–';
            }

            var upBtn = item.querySelector('[data-codec-move="up"]');
            var downBtn = item.querySelector('[data-codec-move="down"]');
            if (upBtn) {
                upBtn.disabled = readOnly || idx === 0;
            }
            if (downBtn) {
                downBtn.disabled = readOnly || idx === items.length - 1;
            }
        });
    }

    function syncAllCodecPriorityLists() {
        document.querySelectorAll('[data-codec-priority-list]').forEach(syncCodecPriorityList);
    }

    if (!window.__aipbxCodecPriorityBound) {
        window.__aipbxCodecPriorityBound = true;

        document.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest ? e.target.closest('[data-codec-move]') : null;
            if (!btn || btn.disabled) {
                return;
            }
            var item = btn.closest('[data-codec-item]');
            var list = btn.closest('[data-codec-priority-list]');
            if (!item || !list) {
                return;
            }
            var dir = btn.getAttribute('data-codec-move');
            if (dir === 'up' && item.previousElementSibling) {
                list.insertBefore(item, item.previousElementSibling);
            } else if (dir === 'down' && item.nextElementSibling) {
                list.insertBefore(item.nextElementSibling, item);
            } else {
                return;
            }
            syncCodecPriorityList(list);
            btn.focus();
        });

        document.addEventListener('change', function (e) {
            var target = e.target;
            if (!target || target.type !== 'checkbox') {
                return;
            }
            var list = target.closest ? target.closest('[data-codec-priority-list]') : null;
            if (list) {
                syncCodecPriorityList(list);
            }
        });

        document.addEventListener('spa:pageLoaded', syncAllCodecPriorityLists);
    }

    syncAllCodecPriorityLists();
})();
