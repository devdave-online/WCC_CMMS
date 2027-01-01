// ==========================================
// AUTONOMOUS INDUSTRIAL TIMER
// Same clock as CMMS hub: minutes from login
// (app_settings session_lockout_time, or a shorter personal override).
// ==========================================
(function() {
    if (/\/login\.php/i.test(location.pathname || '')) return;

    function resolvedSessionMinutes() {
        const debugMinutes = localStorage.getItem('debugTimerMinutes');
        if (debugMinutes) {
            const n = parseFloat(debugMinutes);
            if (!Number.isNaN(n) && n > 0) return n;
        }
        const stored = localStorage.getItem('sessionDurationMins');
        if (stored) {
            const n = parseFloat(stored);
            if (!Number.isNaN(n) && n > 0) return n;
        }
        return 15;
    }

    let SESSION_MINUTES = resolvedSessionMinutes();
    let SESSION_DURATION = SESSION_MINUTES * 60 * 1000;
    const TOTAL_BLOCKS = 60;

    function currentResumePath() {
        const p = (location.pathname || '') + (location.search || '');
        if (!p || p.charAt(0) !== '/' || p.indexOf('//') === 0) return '';
        if (/\/login\.php/i.test(p)) return '';
        return p;
    }

    /*
     * The page to come back to after a session TIMEOUT (OP-58, 2026-10-15). Written here, at the lockout and
     * nowhere else; read by login.php only when the sign-in names no address of its own, and forgotten by the
     * next successful sign-in - so it is used once.
     *
     * Until 2026-10-15 it was written on EVERY page view, to localStorage (shared by all tabs, kept across
     * browser restarts) and to sessionStorage ('wcc_login_next'), undated, and nothing ever removed it. It
     * always held "the last page ever opened", and a sign-in that asked for nothing in particular - or asked
     * for the hub - was sent there: twice to a test record deleted hours earlier.
     *
     * The record is JSON {v:1, path, at, exp}:
     *   path  this page (a same-site path; login.php checks it again, and the server checks the posted value)
     *   at    when it was written, ms
     *   exp   when the session that wrote it ran out (localStorage sessionExpiry), ms; 0 if unknown
     * login.php honours it for at most 60 minutes after `at`, and never later than 60 minutes after `exp`.
     */
    function rememberResume() {
        try {
            sessionStorage.removeItem('wcc_login_next');      /* the pre-OP-58 copy: only ever removed now */
            const p = currentResumePath();
            if (!p) return;
            localStorage.setItem('wcc_resume_path', JSON.stringify({ v: 1, path: p, at: Date.now(), exp: readExpiry() }));
        } catch (e) {}
    }

    function lockout() {
        rememberResume();
        /* this page, named on the sign-in link - an explicit next= wins over anything remembered. The stored copy
           used to stand in when the live path was unusable; it was read here without any check of its age. */
        const next = currentResumePath() || '/hub.php';
        try {
            localStorage.removeItem('sessionExpiry');
            localStorage.removeItem('ppr_session_token');
            localStorage.removeItem('ppr_session_user');
            sessionStorage.removeItem('ppr_session_token');
            sessionStorage.removeItem('ppr_session_user');
        } catch (e) {}
        window.location.href = '/login.php?expired=1&next=' + encodeURIComponent(next);
    }

    function readExpiry() {
        const raw = localStorage.getItem('sessionExpiry');
        const n = raw ? parseFloat(raw) : NaN;
        return Number.isFinite(n) ? n : 0;
    }

    function renderBlocks() {
        const blockContainer = document.getElementById('blockContainer');
        if (!blockContainer) return;
        blockContainer.innerHTML = '';
        for (let i = 0; i < TOTAL_BLOCKS; i++) {
            const block = document.createElement('div');
            block.className = 'time-block';
            blockContainer.appendChild(block);
        }
    }

    function updateVisuals(expiry) {
        const distance = expiry - Date.now();
        if (distance <= 0) {
            lockout();
            return;
        }

        const blockContainer = document.getElementById('blockContainer');
        if (!blockContainer) return;

        const activeBlocks = Math.ceil((distance / SESSION_DURATION) * TOTAL_BLOCKS);
        const blocks = document.querySelectorAll('.time-block');
        let currentColor = '#22c55e';

        blocks.forEach((block, index) => {
            if (index < activeBlocks) {
                if (activeBlocks > 6) {
                    block.style.background = '#22c55e';
                    block.style.boxShadow = '0 0 10px rgba(34, 197, 94, 0.6)';
                    currentColor = '#22c55e';
                } else if (activeBlocks > 2) {
                    block.style.background = '#ea580c';
                    block.style.boxShadow = '0 0 10px rgba(234, 88, 12, 0.8)';
                    currentColor = '#ea580c';
                } else {
                    block.style.background = '#ef4444';
                    block.style.boxShadow = '0 0 10px rgba(239, 68, 68, 0.9)';
                    currentColor = '#ef4444';
                }
            } else {
                block.style.background = 'transparent';
                block.style.boxShadow = 'none';
            }
        });

        const gaugeValue = document.getElementById('miniGaugeValue');
        const gaugeNeedle = document.getElementById('miniGaugeNeedle');
        const gaugeDot = document.getElementById('miniGaugeDot');
        if (gaugeValue) gaugeValue.setAttribute('stroke', currentColor);
        if (gaugeNeedle) gaugeNeedle.setAttribute('stroke', currentColor);
        if (gaugeDot) gaugeDot.setAttribute('fill', currentColor);
    }

    function tick() {
        const currentExpiry = readExpiry();
        if (!currentExpiry) {
            lockout();
            return;
        }
        updateVisuals(currentExpiry);
    }

    function initTimer() {
        SESSION_MINUTES = resolvedSessionMinutes();
        SESSION_DURATION = SESSION_MINUTES * 60 * 1000;
        renderBlocks();

        const now = Date.now();
        let expiry = readExpiry();
        if (expiry && now > expiry) {
            lockout();
            return;
        }
        if (!expiry) {
            expiry = now + SESSION_DURATION;
            try {
                localStorage.setItem('sessionExpiry', String(expiry));
                localStorage.setItem('sessionDurationMins', String(SESSION_MINUTES));
            } catch (e) {}
        }

        tick();
        setInterval(tick, 1000);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initTimer);
    } else {
        initTimer();
    }
})();
