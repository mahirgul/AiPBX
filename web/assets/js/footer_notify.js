/**
 * Shared footer notification & system warning manager (Unified Footer Notification System)
 * AI PBX — PBX, fax & call center portal
 */

(function() {
    'use strict';

    // Notification queue & active state
    let _queue = [];
    let _activeToastTimer = null;
    let _activeToastCount = 0;

    /**
     * Centered floating toast notification (footer center)
     * @param {string} msg
     * @param {string} type - 'success', 'danger', 'warning', 'info'
     * @param {number} durationMs
     */
    function showFooterToast(msg, type = 'success', durationMs = 6000) {
        if (!msg) return;

        let container = document.getElementById('footer-toast-container');
        let legacyToast = document.getElementById('footer-center-toast');

        // Create the main container directly on body so fixed footer stacking contexts never trap it below modals
        if (!container) {
            container = document.createElement('div');
            container.id = 'footer-toast-container';
            container.className = 'footer-toast-container';
            document.body.appendChild(container);
        }

        // Simge Belirleme
        let icon = 'fa-check-circle';
        if (type === 'danger' || type === 'error') icon = 'fa-exclamation-circle';
        else if (type === 'warning') icon = 'fa-exclamation-triangle';
        else if (type === 'info') icon = 'fa-info-circle';

        const closeLabel = (typeof __ === 'function') ? __('js.common.close') : 'Close';
        const toastItem = document.createElement('div');
        toastItem.className = `footer-center-toast toast-${type} toast-enter`;

        const iconEl = document.createElement('i');
        iconEl.className = `fas ${icon} toast-icon`;
        iconEl.setAttribute('aria-hidden', 'true');

        const textEl = document.createElement('span');
        textEl.className = 'toast-text';
        textEl.textContent = String(msg);

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'toast-close-btn';
        closeBtn.title = closeLabel;
        closeBtn.setAttribute('aria-label', closeLabel);
        closeBtn.textContent = '×';

        toastItem.appendChild(iconEl);
        toastItem.appendChild(textEl);
        toastItem.appendChild(closeBtn);
        closeBtn.addEventListener('click', function(e) {
            e.stopPropagation();
            dismissToast(toastItem);
        });

        // Hide/remove the old toast element
        if (legacyToast) {
            legacyToast.style.display = 'none';
        }

        container.appendChild(toastItem);

        // Trigger the entry animation
        requestAnimationFrame(() => {
            toastItem.classList.remove('toast-enter');
            toastItem.classList.add('toast-active');
        });

        // Auto-close timer
        let timer = setTimeout(() => {
            dismissToast(toastItem);
        }, durationMs);

        // Freeze the timer on hover
        toastItem.addEventListener('mouseenter', () => clearTimeout(timer));
        toastItem.addEventListener('mouseleave', () => {
            timer = setTimeout(() => dismissToast(toastItem), 3000);
        });

        // Custom Event Tetikleme
        window.dispatchEvent(new CustomEvent('app:notification', {
            detail: { message: msg, type: type, duration: durationMs }
        }));
    }

    /**
     * Closes the toast notification with an animation
     */
    function dismissToast(el) {
        if (!el || el.classList.contains('toast-leaving')) return;
        el.classList.add('toast-leaving');
        setTimeout(() => {
            if (el.parentNode) {
                el.parentNode.removeChild(el);
            }
        }, 300);
    }

    // Global functions & API definitions
    window.showFooterToast = showFooterToast;

    // Ortak Nesne API: window.notify
    window.notify = {
        show: function(msg, type, duration) { showFooterToast(msg, type || 'info', duration); },
        success: function(msg, duration) { showFooterToast(msg, 'success', duration); },
        warning: function(msg, duration) { showFooterToast(msg, 'warning', duration); },
        danger: function(msg, duration) { showFooterToast(msg, 'danger', duration); },
        error: function(msg, duration) { showFooterToast(msg, 'danger', duration); },
        info: function(msg, duration) { showFooterToast(msg, 'info', duration); }
    };
})();
