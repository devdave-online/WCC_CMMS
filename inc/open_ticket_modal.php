<?php
/**
 * The dialog that asks what to do with a report on a machine that already has an open ticket (OP-104), in the style of its
 * neighbours inc/hold_modal.php and inc/event_class_modal.php. Include it once, outside the form; the page calls
 *
 *     wccOpenTicketAsk(answer, function (choice) { ... send the report again with these fields added ... });
 *
 * with the 409 of api/submit_ticket.php (status 'open_ticket'). It shows what the answer carries and decides nothing: the
 * server checks the choice again. Cancel, Esc and a click beside it only close it; the form behind keeps what was typed.
 * Needs css/ticket-forms.css, inc/i18n.php and inc/csp.php (WCC_CN).
 */
require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
?>
<div id="openTicketModal" class="wcc-modal" role="dialog" aria-modal="true" aria-labelledby="otmTitle" aria-describedby="otmMessage">
    <div class="wcc-modal-content wcc-modal-md">
        <div class="wcc-modal-header">
            <h3 id="otmTitle"><?= __e('ticket.guard.title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('openTicketModal')" aria-label="<?= __e('btn.close') ?>">&times;</button>
        </div>
        <p id="otmMessage" class="otm-message" role="status"></p>
        <div id="otmCards" class="otm-cards"></div>
        <fieldset id="otmChoices" class="otm-choices">
            <legend><?= __e('ticket.guard.question') ?></legend>
            <div id="otmAdd"></div>
            <label class="otm-choice" id="otmVoidRow"><input type="radio" name="otm_choice" id="otmVoid" value="void"> <span id="otmVoidText"></span></label>
            <div class="field otm-reason" id="otmReasonBox" hidden>
                <label for="otmReason"><?= __e('ticket.void_reason_label') ?></label>
                <textarea id="otmReason" rows="2" placeholder="<?= __e('ticket.void_reason_placeholder') ?>" aria-describedby="otmReasonHint"></textarea>
                <p class="otm-hint" id="otmReasonHint"><?= __e('ticket.guard.void_hint') ?></p>
            </div>
            <p class="otm-hint" id="otmWhoVoids"></p>
        </fieldset>
        <div class="wcc-modal-footer">
            <button type="button" class="btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('openTicketModal')"><?= __e('ticket.guard.back') ?></button>
            <button type="button" class="btn btn-primary" id="otmConfirm" data-cn="<?= WCC_CN ?>" data-on-click="wccOpenTicketConfirm()"></button>
        </div>
    </div>
</div>
<script nonce="<?= WCC_CN ?>">
(function () {
    'use strict';
    var answer = null;
    var chosen = null;
    function $(id) { return document.getElementById(id); }
    function tr(key, fallback, vars) { return (typeof t === 'function') ? t(key, vars) : fallback; }
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined && text !== null) { e.textContent = String(text); }   /* names and reports are data, never markup */
        return e;
    }

    function card(k) {
        var c = el('article', 'otm-card');
        var head = el('div', 'otm-card-head');
        var id = el('strong', 'otm-card-id', k.ticket_id);
        id.dir = 'ltr';
        head.appendChild(id);
        head.appendChild(el('span', 'prio-badge badge-' + String(k.priority).replace(/[^a-z]/g, ''), k.priority_label));
        head.appendChild(el('span', 'otm-status', k.status_label));
        if (k.url) {
            var a = el('a', 'otm-link', tr('ticket.guard.open_link', 'Open the ticket'));
            a.href = k.url;
            a.target = '_blank';   /* a new tab: the form behind keeps what was typed */
            a.rel = 'noopener';
            head.appendChild(a);
        }
        c.appendChild(head);
        var fault = el('p', 'otm-fault', k.fault_desc);
        fault.dir = 'auto';
        c.appendChild(fault);
        var facts = el('dl', 'otm-facts');
        [['ticket.guard.f_reported', 'Reported', k.reported_label],
         ['ticket.guard.f_by', 'By', k.reported_by || tr('common.unknown', 'Unknown')],
         ['ticket.guard.f_pic', 'Person in charge', k.pic || tr('ticket.guard.nobody', 'Nobody yet')],
         ['ticket.guard.f_escalated', 'Escalated to', k.escalated_to]].forEach(function (f) {
            if (!f[2]) { return; }
            var pair = el('div');
            pair.appendChild(el('dt', '', tr(f[0], f[1])));
            var dd = el('dd', '', f[2]);
            dd.dir = 'auto';
            pair.appendChild(dd);
            facts.appendChild(pair);
        });
        c.appendChild(facts);
        return c;
    }

    function picked() {
        var r = document.querySelector('#otmChoices input[name="otm_choice"]:checked');
        return r ? r.value : '';
    }
    function sync() {
        var none = !answer || answer.open_tickets.length === 0;
        var isVoid = !none && picked() === 'void';
        $('otmReasonBox').hidden = !isVoid;
        $('otmConfirm').textContent = none ? tr('ticket.guard.create_btn', 'Create a new ticket')
            : (isVoid ? tr('ticket.guard.void_btn', 'Void and open a new ticket') : tr('ticket.guard.add_btn', 'Add my report'));
    }

    window.wccOpenTicketAsk = function (body, onChoose) {
        answer = { open_tickets: Array.isArray(body.open_tickets) ? body.open_tickets : [], can_void: body.can_void === true, min: parseInt(body.void_reason_min, 10) || 1 };
        chosen = onChoose;
        var many = answer.open_tickets.length;
        /* the title says it; the message is for what the title and the cards do not: the list changed, or is empty now */
        $('otmTitle').textContent = many === 0 ? tr('ticket.guard.title_gone', 'The ticket is no longer open') : tr('ticket.guard.title', 'This machine already has an open ticket');
        $('otmMessage').textContent = body.message || '';
        $('otmMessage').hidden = many > 0 && body.changed !== true;
        $('otmCards').replaceChildren.apply($('otmCards'), answer.open_tickets.map(card));
        $('otmAdd').replaceChildren.apply($('otmAdd'), answer.open_tickets.map(function (k, i) {
            var l = el('label', 'otm-choice');
            var r = el('input');
            r.type = 'radio';
            r.name = 'otm_choice';
            r.value = 'add:' + k.ticket_id;
            r.checked = i === 0;
            l.appendChild(r);
            l.appendChild(el('span', '', many === 1 ? tr('ticket.guard.add_one', 'Add my report to this ticket') : tr('ticket.guard.add_to', 'Add my report to ' + k.ticket_id, { id: k.ticket_id })));
            return l;
        }));
        $('otmVoid').checked = false;
        $('otmVoidText').textContent = many === 1 ? tr('ticket.guard.void_one', 'Void this ticket and open a new one')
            : tr('ticket.guard.void_all', 'Void all ' + many + ' and open a new one', { n: many });
        $('otmVoidRow').hidden = !answer.can_void;
        var roles = Array.isArray(body.void_roles) ? body.void_roles : [];
        $('otmWhoVoids').hidden = answer.can_void;
        $('otmWhoVoids').textContent = answer.can_void ? '' : (roles.length
            ? tr('ticket.guard.who_voids', 'Voiding it and opening a new one is up to: ' + roles.join(', '), { roles: roles.join(', ') })
            : tr('ticket.void_needs_perm', 'You do not have permission to void tickets.'));
        $('otmChoices').hidden = many === 0;
        sync();
        openWccModal('openTicketModal');
        var first = document.querySelector('#otmAdd input');
        (first || $('otmConfirm')).focus();
    };

    window.wccOpenTicketConfirm = function () {
        if (!answer || typeof chosen !== 'function') { return; }
        var fields = {};
        if (answer.open_tickets.length > 0) {
            var c = picked();
            if (c === 'void') {
                var reason = $('otmReason').value.trim();
                if (reason.length < answer.min) {
                    showToast(tr('ticket.void_need_reason', 'Say why this ticket is being voided.'), 'warning');
                    $('otmReason').setAttribute('aria-invalid', 'true');
                    $('otmReason').focus();
                    return;
                }
                fields = { open_choice: 'void', void_reason: reason, open_ticket_ids: answer.open_tickets.map(function (k) { return k.ticket_id; }) };
            } else if (c.indexOf('add:') === 0) {
                fields = { open_choice: 'add', open_ticket_id: c.slice(4) };
            } else {
                return;
            }
        }
        closeWccModal('openTicketModal');
        chosen(fields);
    };

    $('otmChoices').addEventListener('change', function () { sync(); if (picked() === 'void') { $('otmReason').focus(); } });
    $('otmReason').addEventListener('input', function () { this.removeAttribute('aria-invalid'); });
})();
</script>
