/**
 * Equipment and tooling documents (DR-07 A16, David 2026-10-21: "owner: each vault").
 *
 * The documents dialog of the equipment record (_eam/equipment.php) and the tooling record (_eam/toolings.php): every
 * reader sees the list and opens a document; holders of the vault's permission (manage_equipment / manage_toolings)
 * also upload one and delete one, here. Uploading used to be possible only from an Admin Panel dialog (manage_settings)
 * and nothing could delete a document. Built with the DOM: a stored title is never parsed as markup.
 *
 *   wccDocsOpen({ entity: 'equipment' | 'tooling', id, name, canEdit, csrf })
 */
(function () {
    'use strict';
    var TYPES = ['SOP', 'Manual', 'Diagram', 'Drawing', 'Calibration', 'Other'];
    var ICONS = { SOP: '🛡️', Manual: '📘', Diagram: '📐' };

    function tr(key, vars) { return (typeof t === 'function') ? t(key, vars) : key; }
    function el(tag, text, css) {
        var e = document.createElement(tag);
        if (text !== undefined && text !== null) { e.textContent = String(text); }
        if (css) { Object.keys(css).forEach(function (k) { e.style[k] = css[k]; }); }
        return e;
    }
    function note(box, text, isError) {
        box.textContent = '';
        box.appendChild(el('div', text, { textAlign: 'center', padding: '20px', color: isError ? 'var(--danger, #ef4444)' : 'var(--text-secondary)' }));
    }

    async function render(o, flash) {
        var box = document.getElementById('docsListContainer');
        note(box, tr('common.loading'));
        var url = o.entity === 'tooling' ? '/api/get_tooling_docs.php?tooling_id=' + encodeURIComponent(o.id)
                                         : '/api/get_equipment_docs.php?equip_id=' + encodeURIComponent(o.id);
        var result;
        try {
            result = await (await fetch(url, { credentials: 'same-origin' })).json();
        } catch (e) {
            note(box, tr(o.entity === 'tooling' ? 'eam.docs.error_loading' : 'eam.equipment.error_loading_docs'), true);
            return;
        }
        box.textContent = '';
        if (flash) {
            var f = el('p', flash.text, { margin: '0', fontWeight: '600', color: flash.ok ? 'var(--success, #10b981)' : 'var(--danger, #ef4444)' });
            f.id = 'docsFlash';
            f.setAttribute('role', 'status');
            box.appendChild(f);
        }
        if (!result || result.status !== 'success') {
            box.appendChild(el('div', (result && result.message) || tr('eam.equipment.error_loading_docs'), { textAlign: 'center', color: 'var(--danger, #ef4444)' }));
            return;
        }
        var docs = result.data || [];
        if (!docs.length) {
            box.appendChild(el('div', tr(o.entity === 'tooling' ? 'eam.toolings.no_documents' : 'eam.equipment.no_documents'),
                { textAlign: 'center', padding: '20px', color: 'var(--text-secondary)' }));
        }
        docs.forEach(function (d) {
            var row = el('div', null, { display: 'flex', alignItems: 'center', gap: '10px' });
            row.className = 'wcc-doc-row';
            row.dataset.docId = d.doc_id;
            /* file_path is path-only; anything that could leave the href is stripped */
            var safePath = String(d.file_path || '').replace(/[^a-zA-Z0-9_\-.\/]/g, '');
            var a = el('a', null, { display: 'flex', alignItems: 'center', gap: '15px', padding: '12px 15px', flex: '1 1 auto', minWidth: '0',
                background: 'rgba(255,255,255,0.05)', border: '1px solid rgba(255,255,255,0.1)', borderRadius: '8px', textDecoration: 'none', color: 'inherit' });
            a.href = '/_doc/' + safePath;
            a.target = '_blank';
            a.rel = 'noopener';
            a.appendChild(el('div', ICONS[d.doc_type] || '📄', { fontSize: '1.8em' }));
            var txt = el('div', null, { flex: '1 1 auto', minWidth: '0' });
            txt.appendChild(el('div', d.doc_title, { fontWeight: 'bold', marginBottom: '4px', overflowWrap: 'anywhere' }));
            txt.appendChild(el('div', tr('eam.equipment.doc_meta', { type: d.doc_type, by: d.uploaded_by }), { fontSize: '0.85em', color: 'var(--text-secondary)' }));
            a.appendChild(txt);
            a.appendChild(el('div', tr('common.open') + ' ↗', { color: 'var(--text-accent)', whiteSpace: 'nowrap' }));
            row.appendChild(a);
            if (o.canEdit) {
                var del = el('button', tr('eam.docs.delete'), { width: 'auto', margin: '0', flex: '0 0 auto' });
                del.type = 'button';
                del.className = 'pill-btn pill-danger pill-sm wcc-doc-delete';
                del.addEventListener('click', function () {
                    var go = function () { remove(o, d); };
                    if (typeof openWccConfirm === 'function') { openWccConfirm(tr('eam.docs.delete_confirm', { title: d.doc_title }), go, tr('eam.docs.delete')); }
                    else if (window.confirm(tr('eam.docs.delete_confirm', { title: d.doc_title }))) { go(); }
                });
                row.appendChild(del);
            }
            box.appendChild(row);
        });
        if (o.canEdit) { box.appendChild(uploadForm(o)); }
    }

    function uploadForm(o) {
        var f = el('form', null, { display: 'flex', flexWrap: 'wrap', gap: '10px', alignItems: 'flex-end', marginTop: '10px',
            paddingTop: '12px', borderTop: '1px solid var(--panel-border, rgba(255,255,255,0.1))' });
        f.id = 'docsUploadForm';
        f.appendChild(el('strong', tr('eam.docs.upload_title'), { flexBasis: '100%' }));
        var title = el('input'); title.type = 'text'; title.name = 'doc_title'; title.required = true; title.maxLength = 255;
        title.placeholder = tr('eam.docs.title'); title.setAttribute('aria-label', tr('eam.docs.title'));
        title.style.flex = '1 1 200px';
        var type = el('select'); type.name = 'doc_type'; type.setAttribute('aria-label', tr('eam.docs.type'));
        TYPES.forEach(function (ty) { var op = el('option', ty); op.value = ty; type.appendChild(op); });
        var file = el('input'); file.type = 'file'; file.name = 'doc_file'; file.required = true;
        file.accept = '.pdf,.docx,.txt,.png,.jpg,.jpeg'; file.setAttribute('aria-label', tr('eam.docs.file'));
        var go = el('button', tr('eam.docs.upload'), { width: 'auto', margin: '0' }); go.type = 'submit'; go.className = 'pill-btn pill-success pill-sm';
        [title, type, file, go].forEach(function (x) { f.appendChild(x); });
        f.addEventListener('submit', async function (ev) {
            ev.preventDefault();
            go.disabled = true;
            var body = new FormData(f);
            body.append('csrf', o.csrf);
            body.append('entity', o.entity);
            body.append(o.entity === 'tooling' ? 'tooling_id' : 'equip_id', String(o.id));
            var r = null;
            try { r = await (await fetch('/api/upload_document.php', { method: 'POST', body: body, credentials: 'same-origin' })).json(); } catch (e) { r = null; }
            await render(o, r && r.status === 'success' ? { ok: true, text: tr('eam.docs.uploaded') }
                                                        : { ok: false, text: (r && r.message) || tr('eam.docs.failed') });
        });
        return f;
    }

    async function remove(o, d) {
        var r = null;
        try {
            r = await (await fetch('/api/delete_document.php', { method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf: o.csrf, entity: o.entity, doc_id: d.doc_id }) })).json();
        } catch (e) { r = null; }
        await render(o, r && r.status === 'success' ? { ok: true, text: tr('eam.docs.deleted') }
                                                    : { ok: false, text: (r && r.message) || tr('eam.docs.failed') });
    }

    window.wccDocsOpen = function (o) {
        document.getElementById('docsModalTitle').textContent =
            tr(o.entity === 'tooling' ? 'eam.setup_vault_toolings.documents_for' : 'eam.equipment.docs_for', { name: o.name });
        document.getElementById('wccDocsModal').style.display = 'flex';
        return render(o, null);
    };
})();
