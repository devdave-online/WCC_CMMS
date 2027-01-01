<?php
/**
 * The early notice under the machine picker of the report forms (OP-104): the machine just picked already has an open
 * ticket. Quiet, and it stops nobody - the question comes from the server when the report is sent. register.php and
 * register_s1.php include it right after #repeat_warning; the page sets $wcc_open_notice_hint, the key of the line that
 * says what to do. js/wcc-equip-picker.js announces the machine with the event 'wcc:equipment'.
 */
require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
$wcc_open_notice_hint = isset($wcc_open_notice_hint) && is_string($wcc_open_notice_hint) ? $wcc_open_notice_hint : 'ticket.guard.notice_hint';
?>
<div id="openTicketNotice" class="open-ticket-notice" role="status" hidden>
    <ul id="openTicketNoticeList"></ul>
    <p><?= __e($wcc_open_notice_hint) ?></p>
</div>
<script nonce="<?= WCC_CN ?>">
(function () {
    'use strict';
    var box = document.getElementById('openTicketNotice');
    var list = document.getElementById('openTicketNoticeList');
    var current = '';
    function tr(key, fallback, vars) { return (typeof t === 'function') ? t(key, vars) : fallback; }
    function row(k) {
        var li = document.createElement('li');
        var text = document.createElement('span');
        text.textContent = tr('ticket.guard.notice_line', 'Already reported: ' + k.ticket_id + ' (' + k.status_label + ', ' + k.reported_label + ')',
            { id: k.ticket_id, status: k.status_label, when: k.reported_label });
        li.appendChild(text);
        var fault = document.createElement('span');
        fault.className = 'open-ticket-fault';
        fault.dir = 'auto';
        fault.textContent = k.fault_desc;
        li.appendChild(fault);
        if (k.url) {
            var a = document.createElement('a');
            a.href = k.url;
            a.target = '_blank';   /* a new tab: the form keeps what was typed */
            a.rel = 'noopener';
            a.textContent = tr('ticket.guard.open_link', 'Open the ticket');
            li.appendChild(a);
        }
        return li;
    }
    document.addEventListener('wcc:equipment', async function (e) {
        var id = String((e.detail && e.detail.equip_id) || '');
        if (id === current) { return; }
        current = id;
        box.hidden = true;
        if (id === '') { return; }
        try {
            var res = await fetch('/api/open_tickets.php?equip_id=' + encodeURIComponent(id));
            var data = await res.json();
            if (current !== id || data.status !== 'success' || !Array.isArray(data.open_tickets)) { return; }   /* another machine was picked meanwhile */
            list.replaceChildren.apply(list, data.open_tickets.map(row));
            box.hidden = data.open_tickets.length === 0;
        } catch (err) {
            current = '';   /* only a notice: the server asks when the report is sent */
        }
    });
})();
</script>
