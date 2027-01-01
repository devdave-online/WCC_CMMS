/*
 * The take-over form's draft (DR-12): saved a moment after typing stops and once more when the page is left, put back on return,
 * removed when the form goes in. Endpoint: api/ticket_draft.php; the server gives the stored draft in data-draft, escaped.
 * The page hands over how its form is read and filled: WccTakeoverDraft.init({ collect, apply }).
 */
(function (root) {
    'use strict';

    function init(form) {
        const holder = document.getElementById('toDraft');
        const said = document.getElementById('toDraftSaid');
        const discard = document.getElementById('toDraftDiscard');
        let timer = null;
        let dirty = false;     /* typed since the last save */
        let stopped = false;   /* sent, discarded, or the ticket is closed */
        let quiet = false;     /* the draft is being put back: that is not typing */
        let running = Promise.resolve();

        const clock = (stamp) => { const m = /(\d{2}:\d{2})(:\d{2})?$/.exec(String(stamp || '')); return m ? m[1] : ''; };
        const say = (key, vars) => { said.textContent = root.t(key, vars); };

        function post(action, extra, leaving) {
            return fetch('/api/ticket_draft.php', {
                method: 'POST', credentials: 'same-origin', keepalive: leaving === true,
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': root.WCC_CSRF || '' },
                body: JSON.stringify(Object.assign({ action: action, ticket_id: holder.dataset.ticket, csrf: root.WCC_CSRF || '' }, extra || {}))
            }).then((r) => r.json().catch(() => ({})).then((j) => ({ code: r.status, json: j || {} })));
        }

        function save(leaving) {
            clearTimeout(timer);
            if (stopped || !dirty) { return; }
            dirty = false;
            say('wo.takeover.draft_saving');
            const draft = form.collect();
            /* one after the other: an older save must not arrive after a newer one. On leaving there is no "after". */
            const go = () => post('save', { draft: draft }, leaving).then((r) => {
                if (stopped) { return; }
                if (r.code === 200) { say('wo.takeover.draft_saved', { time: clock(r.json.saved_at) }); discard.hidden = false; return; }
                if (r.code === 409) { stopped = true; said.textContent = r.json.message || root.t('wo.takeover.draft_failed'); return; }
                dirty = true;
                say(r.code === 401 || r.code === 403 ? 'wo.takeover.draft_session' : (r.code === 413 ? 'wo.takeover.draft_too_large' : 'wo.takeover.draft_failed'));
            }).catch(() => { dirty = true; if (!stopped) { say('wo.takeover.draft_failed'); } });
            running = leaving ? go() : running.then(go);
        }

        function typed() {
            if (stopped || quiet) { return; }
            dirty = true;
            clearTimeout(timer);
            timer = setTimeout(save, 1500);
        }

        const box = holder.closest('.form-container');
        box.addEventListener('input', typed);
        box.addEventListener('change', typed);
        box.addEventListener('click', (e) => { if (e.target.closest('#partRows button')) { typed(); } });
        root.addEventListener('pagehide', () => save(true));

        discard.addEventListener('click', () => root.openWccConfirm(root.t('wo.takeover.draft_discard_confirm'), () => {
            clearTimeout(timer);
            stopped = true;
            running.then(() => post('discard')).then((r) => {
                if (r.code !== 200) { throw new Error(String(r.code)); }
                location.replace(location.href);   /* the page's own starting values again */
            }).catch(() => { stopped = false; say('wo.takeover.draft_failed'); });
        }, root.t('wo.takeover.draft_discard')));

        if (holder.dataset.draft) {
            quiet = true;
            try { form.apply(JSON.parse(holder.dataset.draft)); } finally { quiet = false; }
            say('wo.takeover.draft_restored', { time: clock(holder.dataset.savedAt) });
            discard.hidden = false;
        }

        return {
            /** before the form is sent: no save may arrive after it */
            stop: () => { stopped = true; clearTimeout(timer); return running; },
            /** the form was refused: keep saving */
            resume: () => { stopped = false; dirty = true; save(); }
        };
    }

    root.WccTakeoverDraft = { init: init };
})(window);
