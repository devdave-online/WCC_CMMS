/**
 * OP-108: the equipment list as an Excel file. Collects the view as it stands - the server search, the text typed in the
 * box, the filter menus and the column filters - and posts it to _eam/equipment_export.php, which
 * applies it to every machine, not only the loaded page. Used by _eam/equipment.php and _eam/setup_vault_equipment.php:
 * each heading cell carries data-field, the name of the column it filters.
 */
function wccEquipmentView(tableId, page) {
    var table = document.getElementById(tableId);
    var heads = table ? table.querySelectorAll('thead tr:first-child > th') : [];
    var field = function (i) { return heads[i] ? heads[i].getAttribute('data-field') : null; };
    var picked = function (id) {
        return Array.prototype.map.call(document.querySelectorAll('#' + id + ' input[type=checkbox]:checked'), function (cb) { return cb.value; });
    };
    var box = document.getElementById('ledgerSearch');
    var q = (new URL(window.location.href).searchParams.get('q') || '').trim();
    var typed = box ? box.value.trim() : '';
    var cols = [];
    if (table) {
        table.querySelectorAll('.col-filter').forEach(function (el) {
            var f = field(parseInt(el.getAttribute('data-col'), 10));
            if (f && el.value.trim() !== '') { cols.push([f, el.value.trim()]); }
        });
    }
    return {
        page: page, q: q, text: typed === q ? '' : typed,
        workshops: picked('menuPlant'), lines: picked('menuLine'), categories: picked('menuCategory'), cols: cols
    };
}

function wccEquipmentExport(btn) {
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = '/_eam/equipment_export.php';
    form.hidden = true;
    var add = function (name, value) {
        var i = document.createElement('input');
        i.type = 'hidden';
        i.name = name;
        i.value = value;
        form.appendChild(i);
    };
    add('csrf', btn.getAttribute('data-csrf'));
    add('view', JSON.stringify(wccEquipmentView(btn.getAttribute('data-table'), btn.getAttribute('data-page'))));
    document.body.appendChild(form);
    form.submit();
    form.remove();
    /* the file takes a moment on a large register: no second one from a double click */
    btn.disabled = true;
    setTimeout(function () { btn.disabled = false; }, 2000);
    if (typeof showToast === 'function') { showToast(t('eam.equipment_export.started'), 'info'); }
}
