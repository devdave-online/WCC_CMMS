function resetWccModalUI() {
    const titleEl = document.getElementById('wccModalTitle');
    const iconEl = document.getElementById('wccModalIcon');
    const cancelBtn = document.getElementById('wccConfirmCancelBtn');
    const actionBtn = document.getElementById('wccConfirmActionBtn');

    titleEl.innerText = (typeof t === 'function' ? t('modal.are_you_sure') : 'Are you sure?');
    iconEl.innerHTML = '⚠️';
    iconEl.style.color = 'var(--danger)';
    iconEl.style.background = 'var(--danger-bg)';
    cancelBtn.style.display = 'inline-flex';
    actionBtn.className = 'btn btn-danger';
    actionBtn.style.padding = '10px 20px';
}

/* closeWccConfirm() hides the dialog 300 ms after it fades. A dialog opened inside that window - an alert from a
   confirm's own callback - was shown and then hidden by the old timer (lane UXB, 2026-10-15: visible at +50 ms, gone at
   +500 ms). Opening cancels a pending hide. */
function wccCancelPendingModalHide() {
    if (window.wccModalHideTimer) {
        clearTimeout(window.wccModalHideTimer);
        window.wccModalHideTimer = null;
    }
}

function openWccConfirm(message, actionUrlOrCallback, buttonText) {
    wccCancelPendingModalHide();
    if (buttonText === undefined || buttonText === null) {
        buttonText = (typeof t === 'function' ? t('common.confirm') : 'Confirm');
    }
    resetWccModalUI();
    const modal = document.getElementById('wccGlobalConfirmModal');
    if (!modal) {
        // Fallback if confirm overlay failed to load
        if (typeof actionUrlOrCallback === 'function') {
            if (window.confirm(String(message || 'Confirm?'))) actionUrlOrCallback();
        } else if (typeof actionUrlOrCallback === 'string' && window.confirm(String(message || 'Confirm?'))) {
            window.location.href = actionUrlOrCallback;
        }
        return;
    }
    const msgEl = document.getElementById('wccConfirmMessage');
    const btnEl = document.getElementById('wccConfirmActionBtn');
    const content = modal.querySelector('.wcc-modal-content');

    if (msgEl) msgEl.innerText = message == null ? '' : String(message);
    if (btnEl) btnEl.innerText = buttonText;

    if (btnEl) {
        btnEl.onclick = function(e) {
            e.preventDefault();
            e.stopPropagation();
            if (typeof actionUrlOrCallback === 'function') {
                closeWccConfirm();
                // Defer so modal close animation / focus steal does not cancel submit
                window.setTimeout(function () { actionUrlOrCallback(); }, 0);
            } else if (typeof actionUrlOrCallback === 'string') {
                window.location.href = actionUrlOrCallback;
            }
        };
    }

    modal.classList.add('open');
    modal.style.display = 'flex';
    if (content) {
        void modal.offsetWidth;
        content.style.transform = 'translateY(0)';
        content.style.opacity = '1';
    }
    var cancelBtn = document.getElementById('wccConfirmCancelBtn');
    if (cancelBtn) cancelBtn.focus();
}

function openWccAlert(title, message, redirectUrl = null) {
    wccCancelPendingModalHide();
    resetWccModalUI();
    const modal = document.getElementById('wccGlobalConfirmModal');
    const msgEl = document.getElementById('wccConfirmMessage');
    const btnEl = document.getElementById('wccConfirmActionBtn');
    const cancelBtn = document.getElementById('wccConfirmCancelBtn');
    const titleEl = document.getElementById('wccModalTitle');
    const iconEl = document.getElementById('wccModalIcon');
    const content = modal.querySelector('.wcc-modal-content');

    titleEl.innerText = title;
    msgEl.innerText = message;
    cancelBtn.style.display = 'none';
    const errTitle = (typeof t === 'function' ? t('common.error') : 'Error');
    const valTitle = (typeof t === 'function' ? t('common.validation_error') : 'Validation Error');
    const isError = (title === 'Error' || title === errTitle || title.includes('Validation') || title === valTitle);
    const isWarning = title.includes('Warning');
    
    btnEl.style = 'padding: 10px 20px;'; // reset
    
    if (isError) {
        iconEl.innerHTML = '🛑';
        iconEl.style.color = 'var(--danger)';
        iconEl.style.background = 'var(--danger-bg)';
        btnEl.className = 'btn btn-danger';
        btnEl.innerText = (typeof t === 'function' ? t('common.ok') : 'OK');
    } else if (isWarning) {
        iconEl.innerHTML = '⚠️';
        iconEl.style.color = '#eab308';
        iconEl.style.background = 'rgba(234,179,8,0.1)';
        btnEl.className = 'btn';
        btnEl.style.backgroundColor = '#eab308';
        btnEl.style.color = '#1e293b';
        btnEl.style.border = 'none';
    } else {
        iconEl.innerHTML = '✅';
        iconEl.style.color = 'var(--success)';
        iconEl.style.background = 'var(--success-bg)';
        btnEl.className = 'btn btn-primary';
    }

    if (!isError) {
        // Premium feature: 5 second auto-close/redirect
        if (window.wccAlertInterval) clearInterval(window.wccAlertInterval);
        let countdown = 5;
        const okLabel = function(n) {
            return (typeof t === 'function' ? t('modal.ok_countdown', { n: n }) : ('OK (' + n + 's)'));
        };
        btnEl.innerText = okLabel(countdown);

        window.wccAlertInterval = setInterval(() => {
            countdown--;
            if (countdown > 0) {
                btnEl.innerText = okLabel(countdown);
            } else {
                clearInterval(window.wccAlertInterval);
                btnEl.click();
            }
        }, 1000);
    }

    btnEl.onclick = function(e) {
        e.preventDefault();
        if (window.wccAlertInterval) clearInterval(window.wccAlertInterval);
        if (redirectUrl) {
            window.location.href = redirectUrl;
        } else {
            closeWccConfirm();
        }
    };

    modal.style.display = 'flex';
    void modal.offsetWidth;
    content.style.transform = 'translateY(0)';
    content.style.opacity = '1';
    btnEl.focus();
}

function closeWccConfirm() {
    const modal = document.getElementById('wccGlobalConfirmModal');
    if (!modal) return;
    const content = modal.querySelector('.wcc-modal-content');

    if (window.wccAlertInterval) clearInterval(window.wccAlertInterval);
    if (content) {
        content.style.transform = 'translateY(-20px)';
        content.style.opacity = '0';
    }

    wccCancelPendingModalHide();
    window.wccModalHideTimer = setTimeout(function () {
        window.wccModalHideTimer = null;
        modal.style.display = 'none';
        modal.classList.remove('open');
    }, 300);
}

// Esc closes the confirm/alert dialog
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        const modal = document.getElementById('wccGlobalConfirmModal');
        if (modal && modal.style.display === 'flex') closeWccConfirm();
    }
});

/* ------------------------------------------------------------------------------------------
 * What a data-on-* handler cannot say inline. The strict-CSP runtime (js/wcc-csp.js) has no
 * function literals and no timers, and these were the three shapes that needed them:
 *   confirm, then submit a form        wccConfirmSubmit(this.form, 'Delete this vendor?', 'Delete')
 *   confirm, then call a page function wccConfirmThen('Reset the password?', 'Reset', resetPassword, 42)
 *   copy a value and say so            wccCopyFrom(this, 'tempPwBox')
 * wccConfirmThen takes the FUNCTION, not its name, so it adds no call-by-name capability.
 * ------------------------------------------------------------------------------------------ */
function wccConfirmSubmit(form, message, buttonText) {
    var f = typeof form === 'string' ? document.getElementById(form) : form;
    if (!f) { return false; }
    openWccConfirm(message, function () { f.submit(); }, buttonText);
    return false;
}
function wccConfirmThen(message, buttonText, fn) {
    var args = Array.prototype.slice.call(arguments, 3);
    if (typeof fn !== 'function') { return false; }
    openWccConfirm(message, function () { fn.apply(null, args); }, buttonText);
    return false;
}
function wccCopyFrom(button, sourceId) {
    var src = document.getElementById(sourceId);
    if (!src || !navigator.clipboard) { return false; }
    var label = button.innerText;
    navigator.clipboard.writeText(src.innerText).then(function () {
        button.innerText = (typeof t === 'function' ? t('common.copied') : 'Copied!');
        setTimeout(function () { button.innerText = label; }, 2000);
    });
    return false;
}
