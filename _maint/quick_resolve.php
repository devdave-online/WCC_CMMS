<?php 


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('create_tickets');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

/* Switched off in Admin Panel -> Quick Resolve. The hub tile is hidden too, and
   api/submit_instant_resolve.php refuses on its own account - hiding a link disables
   nothing by itself. */
require_once __DIR__ . '/../inc/quick_resolve.php';
$qr = wcc_quick_resolve_settings($pdo);
if (!$qr['enabled']) {
    header('Location: /hub.php?msg=quick_resolve_off', true, 302);
    exit;
}

try {
    $workshops = $pdo->query("SELECT * FROM workshops ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $lines = $pdo->query("SELECT * FROM production_lines ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { wcc_user_error(__('error.load.page'), 'quick_resolve: ' . $e->getMessage()); }
?>
<?php
$page_title = __('ticket.quick_resolve_title');
require_once __DIR__ . '/../inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    /* Duration chips: one tap, thumb sized, and the whole choice set visible at a glance -
       a technician at the machine knows "about a quarter of an hour", not "started 14:32". */
    .qr-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
    .qr-chip {
        min-width: 54px; padding: 11px 15px; border-radius: 999px; cursor: pointer;
        border: 1px solid var(--panel-border, rgba(255,255,255,0.15));
        background: rgba(0,0,0,0.18); color: var(--text-primary, #e2e8f0);
        font-size: 1em; font-weight: 700; line-height: 1;
    }
    .qr-chip:hover { border-color: var(--text-accent); }
    .qr-chip:focus-visible { outline: 2px solid var(--text-accent); outline-offset: 2px; }
    .qr-chip-on { background: var(--text-accent); color: #0f172a; border-color: var(--text-accent); }
    .searchbox-container { position: relative; width: 100%; }
    .searchbox-dropdown {
        position: absolute; top: 100%; left: 0; right: 0;
        background: var(--modal-bg, var(--panel-bg)); border: 1px solid var(--panel-border);
        border-radius: var(--radius-sm); max-height: 250px; overflow-y: auto;
        z-index: 1000; display: none; box-shadow: var(--shadow-2);
    }
    .searchbox-item {
        padding: 10px; cursor: pointer; border-bottom: 1px solid var(--panel-border);
        display: flex; flex-direction: column; gap: 4px;
    }
    .searchbox-item:hover { background: var(--table-row-hover); }
    .item-name { font-weight: bold; color: var(--text-accent); }
    .item-uuid { font-family: monospace; font-size: var(--fs-xs); color: var(--text-secondary); }
    .searchbox-empty { padding: 10px; color: var(--text-muted); }
</style>
<?php include __DIR__ . '/../nav.php'; ?>

<div class="form-container">
    <div class="page-header">
        <h1>⚡ <?= __e('ticket.quick_resolve_title') ?></h1>
        <a href="/hub.php" class="nav-btn">🏠 <?= __e('common.hub') ?></a>
    </div>

    <div class="grid-2" data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 15px;">
        <div>
            <label for="filter_workshop_input"><?= __e('ticket.filter_workshop') ?></label>
            <div class="searchbox-container">
                <input type="text" id="filter_workshop_input" placeholder="<?= __e('ticket.all_workshops') ?>" autocomplete="off">
                <input type="hidden" id="filter_workshop" value="">
                <div id="workshop_dropdown" class="searchbox-dropdown"></div>
            </div>
        </div>
        <div>
            <label for="filter_line_input"><?= __e('ticket.filter_line') ?></label>
            <div class="searchbox-container">
                <input type="text" id="filter_line_input" placeholder="<?= __e('ticket.all_lines') ?>" autocomplete="off">
                <input type="hidden" id="filter_line" value="">
                <div id="line_dropdown" class="searchbox-dropdown"></div>
            </div>
        </div>
    </div>

    <label for="equip_search"><?= __e('ticket.search_equip_label') ?></label>
    <div class="searchbox-container">
        <input type="text" id="equip_search" placeholder="<?= __e('ticket.equip_search') ?>" autocomplete="off">
        <input type="hidden" id="equip_id" required>
        <div id="searchbox_dropdown" class="searchbox-dropdown"></div>
    </div>

    <div class="grid-2" data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;">
        <div><label for="equip_name"><?= __e('ticket.equip_name_label') ?></label><input type="text" id="equip_name" readonly></div>
        <div><label for="equip_line"><?= __e('ticket.plant_line_label') ?></label><input type="text" id="equip_line" readonly></div>
    </div>

    <label for="tech_name"><?= __e('ticket.technician_name') ?></label>
    <input type="text" id="tech_name" value="<?= htmlspecialchars($_SESSION['full_name'] ?? ($_SESSION['username'] ?? __('common.unknown'))) ?>" readonly>
    <input type="hidden" id="logged_in_user" value="<?= htmlspecialchars($_SESSION['username'] ?? '') ?>">

    <label for="action_taken"><?= __e('ticket.fix_desc_label') ?></label>
    <input type="text" id="action_taken" placeholder="<?= __e('ticket.action_placeholder') ?>" required>
    <label id="qrDurationLabel" data-cn="<?= WCC_CN ?>" data-css="margin-top:14px; display:block;"><?= __e('ticket.duration_label') ?></label>
    <div class="qr-chips" role="group" aria-labelledby="qrDurationLabel">
<?php foreach ($qr['presets'] as $qrMin): $qrOn = ((int)$qrMin === (int)$qr['default_minutes']); ?>
        <button type="button" class="qr-chip<?= $qrOn ? ' qr-chip-on' : '' ?>" data-minutes="<?= (int)$qrMin ?>"
                aria-pressed="<?= $qrOn ? 'true' : 'false' ?>" data-cn="<?= WCC_CN ?>" data-on-click="qrPickPreset(this)"><?= (int)$qrMin ?></button>
<?php endforeach; ?>
        <button type="button" id="qrOtherBtn" class="qr-chip" aria-pressed="false" data-cn="<?= WCC_CN ?>" data-on-click="qrPickOther()"><?= __e('ticket.duration_other') ?></button>
    </div>
    <div id="qrOtherWrap" data-cn="<?= WCC_CN ?>" data-css="display:none; margin-top:8px;">
        <input type="number" id="qrOtherMinutes" min="1" max="<?= (int)$qr['max_minutes'] ?>" step="1" inputmode="numeric"
               data-cn="<?= WCC_CN ?>" data-css="width:150px;" placeholder="<?= __e('ticket.duration_other_placeholder', ['max' => (int)$qr['max_minutes']]) ?>"
               data-on-input="qrOtherChanged()">
    </div>
    <input type="hidden" id="duration_minutes" value="<?= (int)$qr['default_minutes'] ?>">
    <p class="muted" data-cn="<?= WCC_CN ?>" data-css="margin: 8px 0 0; font-size: 0.9em; color: var(--text-secondary);"><?= __e('ticket.duration_hint') ?></p>
    <p id="qrLongHint" class="muted" data-cn="<?= WCC_CN ?>" data-css="display:none; margin: 6px 0 0; font-size: 0.9em; color: var(--text-secondary);"><?= __e('ticket.duration_long_hint') ?></p>

    <button id="submitBtn" data-cn="<?= WCC_CN ?>" data-on-click="submitInstantResolve()" class="btn btn-primary btn-block" data-css="margin-top: 10px;"><?= __e('ticket.log_close_instantly') ?></button>
</div>

<script nonce="<?= WCC_CN ?>">
    let equipmentData = [];
    let filteredEquipment = [];
    let productionLines = <?= json_encode($lines, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const allWorkshops = <?= json_encode($workshops, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const allLines = productionLines;
    let isSlotMode = false;
    let currentLineSlots = [];

    const esc = (s) => (typeof escapeHtml === 'function' ? escapeHtml : (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])))(s);

    window.onload = async function() {
        try {
            const resp = await fetch('/api/get_equipment.php');
            const result = await resp.json();
            if(result.status === 'success') {
                equipmentData = result.data;
                filteredEquipment = [...equipmentData];
            }
        } catch (e) { console.error("Equip load error"); }

        document.getElementById('equip_search').addEventListener('input', function() { renderSearchDropdown(this.value.trim().toLowerCase()); });
        document.getElementById('equip_search').addEventListener('focus', function() { renderSearchDropdown(this.value.trim().toLowerCase()); });
        document.getElementById('filter_workshop_input').addEventListener('input', function() { renderWorkshopDropdown(this.value.trim().toLowerCase()); });
        document.getElementById('filter_workshop_input').addEventListener('focus', function() { renderWorkshopDropdown(this.value.trim().toLowerCase()); });
        document.getElementById('filter_line_input').addEventListener('input', function() { renderLineDropdown(this.value.trim().toLowerCase()); });
        document.getElementById('filter_line_input').addEventListener('focus', function() { renderLineDropdown(this.value.trim().toLowerCase()); });

        document.addEventListener('click', function(e) {
            if(!e.target.closest('#filter_workshop_input') && !e.target.closest('#workshop_dropdown')) {
                document.getElementById('workshop_dropdown').style.display = 'none';
            }
            if(!e.target.closest('#filter_line_input') && !e.target.closest('#line_dropdown')) {
                document.getElementById('line_dropdown').style.display = 'none';
            }
            if(!e.target.closest('#equip_search') && !e.target.closest('#searchbox_dropdown')) {
                document.getElementById('searchbox_dropdown').style.display = 'none';
            }
        });
    };

    function renderWorkshopDropdown(query) {
        const dropdown = document.getElementById('workshop_dropdown');
        dropdown.innerHTML = '';

        let matches = allWorkshops.filter(w => !query || (w.name && w.name.toLowerCase().includes(query)) ||
            (w.location && String(w.location).toLowerCase().includes(query)) ||
            String(w.display_order ?? '').includes(query));

        const clearDiv = document.createElement('div');
        clearDiv.className = 'searchbox-item';
        clearDiv.innerHTML = `<span class="item-name" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);">${esc(typeof t === 'function' ? t('ticket.picker.clear') : '-- Clear selection --')}</span>`;
        clearDiv.onclick = function() {
            document.getElementById('filter_workshop').value = '';
            document.getElementById('filter_workshop_input').value = '';
            document.getElementById('filter_line').value = '';
            document.getElementById('filter_line_input').value = '';
            dropdown.style.display = 'none';
            filterEquipment();
        };
        dropdown.appendChild(clearDiv);

        if (matches.length === 0) {
            dropdown.innerHTML += '<div class="searchbox-empty">' + esc(typeof t === 'function' ? t('ticket.picker.no_workshops') : 'No workshops found.') + '</div>';
            dropdown.style.display = 'block'; return;
        }

        matches.forEach(w => {
            const div = document.createElement('div');
            div.className = 'searchbox-item';
            const loc = w.location ? ' · ' + esc(w.location) : '';
            div.innerHTML = `
                <span class="item-name">${esc((w.display_order ? w.display_order + ' - ' : '') + w.name)}</span>
                <span class="item-uuid">Workshop #${esc(w.display_order ?? '—')}${loc}</span>
            `;
            div.onclick = function() {
                document.getElementById('filter_workshop').value = w.workshop_id;
                document.getElementById('filter_workshop_input').value = (w.display_order ? w.display_order + ' - ' : '') + w.name;
                document.getElementById('filter_line').value = '';
                document.getElementById('filter_line_input').value = '';
                dropdown.style.display = 'none';
                filterEquipment();
            };
            dropdown.appendChild(div);
        });
        dropdown.style.display = 'block';
    }

    function renderLineDropdown(query) {
        const dropdown = document.getElementById('line_dropdown');
        dropdown.innerHTML = '';

        const w_id = document.getElementById('filter_workshop').value;
        let validLines = allLines;
        if (w_id) {
            validLines = allLines.filter(l => String(l.workshop_id) === String(w_id));
        }

        let matches = validLines.filter(l => !query || (l.name && l.name.toLowerCase().includes(query)) ||
            (l.sub_segment_id && String(l.sub_segment_id).toLowerCase().includes(query)) ||
            (l.old_code && String(l.old_code).toLowerCase().includes(query)));

        const clearDiv = document.createElement('div');
        clearDiv.className = 'searchbox-item';
        clearDiv.innerHTML = `<span class="item-name" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);">${esc(typeof t === 'function' ? t('ticket.picker.clear') : '-- Clear selection --')}</span>`;
        clearDiv.onclick = function() {
            document.getElementById('filter_line').value = '';
            document.getElementById('filter_line_input').value = '';
            dropdown.style.display = 'none';
            filterEquipment();
        };
        dropdown.appendChild(clearDiv);

        if (matches.length === 0) {
            dropdown.innerHTML += '<div class="searchbox-empty">' + esc(typeof t === 'function' ? t('ticket.picker.no_lines') : 'No lines found.') + '</div>';
            dropdown.style.display = 'block'; return;
        }

        matches.forEach(l => {
            const div = document.createElement('div');
            div.className = 'searchbox-item';
            const code = esc(l.sub_segment_id || l.line_id);
            div.innerHTML = `
                <span class="item-name">${esc(l.name)}</span>
                <span class="item-uuid">Line Code: ${code}</span>
            `;
            div.onclick = function() {
                document.getElementById('filter_line').value = l.line_id;
                document.getElementById('filter_line_input').value = l.name;
                if (!w_id) {
                    const ws = allWorkshops.find(w => String(w.workshop_id) === String(l.workshop_id));
                    if (ws) {
                        document.getElementById('filter_workshop').value = ws.workshop_id;
                        document.getElementById('filter_workshop_input').value = (ws.display_order ? ws.display_order + ' - ' : '') + ws.name;
                    }
                }
                dropdown.style.display = 'none';
                filterEquipment();
            };
            dropdown.appendChild(div);
        });
        dropdown.style.display = 'block';
    }

    async function fetchLineSlots(line_id) {
        try {
            const resp = await fetch('/api/get_line_slots.php?line_id=' + line_id);
            const res = await resp.json();
            if (res.status === 'success') {
                isSlotMode = true;
                currentLineSlots = res.data;
                document.getElementById('equip_id').value = '';
                document.getElementById('equip_search').value = '';
                autoFillEquipment();
                renderSearchDropdown(document.getElementById('equip_search').value.trim().toLowerCase());
            }
        } catch (e) { console.error("Slot load error", e); }
    }

    function filterEquipment() {
        const w_id = document.getElementById('filter_workshop').value;
        const l_id = document.getElementById('filter_line').value;

        if (l_id) {
            fetchLineSlots(l_id);
            return;
        }

        isSlotMode = false;

        filteredEquipment = equipmentData.filter(item => {
            if (w_id && String(item.workshop_id) !== String(w_id)) return false;
            return true;
        });

        const currentSelectedId = document.getElementById('equip_id').value;
        if (currentSelectedId) {
            if (!filteredEquipment.find(e => String(e.equip_id) === String(currentSelectedId))) {
                document.getElementById('equip_id').value = '';
                document.getElementById('equip_search').value = '';
                autoFillEquipment();
            }
        }
        renderSearchDropdown(document.getElementById('equip_search').value.trim().toLowerCase());
    }

    function renderSearchDropdown(query) {
        const dropdown = document.getElementById('searchbox_dropdown');
        dropdown.innerHTML = '';

        if (isSlotMode) {
            if (currentLineSlots.length === 0) {
                dropdown.innerHTML = '<div class="searchbox-empty">' + (typeof t === 'function' ? t('ticket.no_equipment') : 'This line has no slots configured.') + '</div>';
                dropdown.style.display = 'block'; return;
            }
            const matches = currentLineSlots.filter(item => {
                if(!query) return true;
                return (item.slot_name && item.slot_name.toLowerCase().includes(query)) ||
                       (item.equip_name && item.equip_name.toLowerCase().includes(query)) ||
                       (item.asset_uuid && String(item.asset_uuid).toLowerCase().includes(query));
            });

            if (matches.length === 0) {
                dropdown.innerHTML = '<div class="searchbox-empty">' + (typeof t === 'function' ? t('ticket.no_equipment') : 'No matching slots.') + '</div>';
                dropdown.style.display = 'block'; return;
            }

            matches.forEach(item => {
                const div = document.createElement('div');
                div.className = 'searchbox-item';
                const sName = esc(item.slot_name);
                const eName = esc(item.equip_name || (typeof t === 'function' ? t('ticket.picker.no_equipment_mapped') : 'No equipment mapped'));
                const eUuid = esc(item.asset_uuid || (typeof t === 'function' ? t('common.na') : 'N/A'));
                const badge = Number(item.is_placeholder) !== 1 ? '' : '<span data-cn="<?= WCC_CN ?>" data-css="color:var(--warning); font-size:10px; margin-left:5px;">(Phantom)</span>';
                div.innerHTML = `
                    <span class="item-name">Slot: ${sName} ${badge}</span>
                    <span class="item-uuid">${eName} · UUID: ${eUuid}</span>
                `;
                div.onclick = function() {
                    if (!item.allocated_equip_id) {
                        alert(<?= __js('ticket.picker.slot_unallocated') ?>);
                        return;
                    }
                    document.getElementById('equip_id').value = item.allocated_equip_id;
                    document.getElementById('equip_search').value = item.slot_name + " (" + (item.equip_name || 'Unmapped') + ")";
                    dropdown.style.display = 'none';

                    const spoofed = {
                        equip_id: item.allocated_equip_id,
                        equip_name: item.equip_name || (item.slot_name + "_ph"),
                        plant_name: document.getElementById('filter_workshop_input').value,
                        line_name: document.getElementById('filter_line_input').value,
                        recent_count: item.recent_count || 0
                    };
                    const idx = equipmentData.findIndex(e => String(e.equip_id) === String(item.allocated_equip_id));
                    if (idx === -1) equipmentData.push(spoofed);
                    else equipmentData[idx] = Object.assign(equipmentData[idx], spoofed);

                    autoFillEquipment();
                };
                dropdown.appendChild(div);
            });
            dropdown.style.display = 'block';
            return;
        }

        if (filteredEquipment.length === 0) {
            dropdown.style.display = 'none'; return;
        }

        const matches = filteredEquipment.filter(item => {
            if(!query) return true;
            return (item.equip_name && item.equip_name.toLowerCase().includes(query)) ||
                   (item.asset_uuid && item.asset_uuid.toLowerCase().includes(query)) ||
                   (item.plant_name && String(item.plant_name).toLowerCase().includes(query)) ||
                   (item.line_name && String(item.line_name).toLowerCase().includes(query));
        });

        if (matches.length === 0) {
            dropdown.innerHTML = '<div class="searchbox-empty">' + (typeof t === 'function' ? t('ticket.no_equipment') : 'No equipment found.') + '</div>';
            dropdown.style.display = 'block'; return;
        }

        matches.forEach(item => {
            const div = document.createElement('div');
            div.className = 'searchbox-item';
            const eName = esc(item.equip_name);
            const eUuid = esc(item.asset_uuid || (typeof t === 'function' ? t('common.na') : 'N/A'));
            const where = [item.plant_name, item.line_name].filter(Boolean).map(esc).join(' / ');
            div.innerHTML = `
                <span class="item-name">${eName}</span>
                <span class="item-uuid">UUID: ${eUuid}${where ? ' · ' + where : ''}</span>
            `;
            div.onclick = function() {
                document.getElementById('equip_id').value = item.equip_id;
                document.getElementById('equip_search').value = item.equip_name;
                dropdown.style.display = 'none';
                autoFillEquipment();
            };
            dropdown.appendChild(div);
        });

        dropdown.style.display = 'block';
    }

    function autoFillEquipment() {
        const selectedId = document.getElementById('equip_id').value;
        const machine = equipmentData.find(item => String(item.equip_id) === String(selectedId));
        if (machine) {
            document.getElementById('equip_name').value = machine.equip_name;
            const na = (typeof t === 'function' ? t('common.na') : 'N/A');
            let pName = machine.plant_name || na;
            let lName = machine.line_name || na;
            document.getElementById('equip_line').value = pName + " / " + lName;
        } else {
            document.getElementById('equip_name').value = "";
            document.getElementById('equip_line').value = "";
        }
    }

    /* Duration chips. The hidden field carries the one value that gets submitted; empty
       means "nothing chosen", and the submit refuses instead of inventing a number. */
    const QR_MAX = <?= (int)$qr['max_minutes'] ?>;
    const QR_ADVISORY_OVER = 60;

    function qrSetMinutes(minutes) {
        document.getElementById('duration_minutes').value = minutes ? String(minutes) : '';
        document.getElementById('qrLongHint').style.display = (minutes && minutes > QR_ADVISORY_OVER) ? '' : 'none';
    }
    function qrClearChips() {
        document.querySelectorAll('.qr-chip').forEach(function (b) {
            b.classList.remove('qr-chip-on');
            b.setAttribute('aria-pressed', 'false');
        });
    }
    function qrPickPreset(btn) {
        qrClearChips();
        btn.classList.add('qr-chip-on');
        btn.setAttribute('aria-pressed', 'true');
        document.getElementById('qrOtherWrap').style.display = 'none';
        qrSetMinutes(parseInt(btn.dataset.minutes, 10));
    }
    function qrPickOther() {
        qrClearChips();
        const btn = document.getElementById('qrOtherBtn');
        btn.classList.add('qr-chip-on');
        btn.setAttribute('aria-pressed', 'true');
        document.getElementById('qrOtherWrap').style.display = '';
        document.getElementById('qrOtherMinutes').focus();
        qrOtherChanged();
    }
    function qrOtherChanged() {
        const raw = String(document.getElementById('qrOtherMinutes').value || '').trim();
        const n = /^[0-9]+$/.test(raw) ? parseInt(raw, 10) : 0;
        qrSetMinutes((n >= 1 && n <= QR_MAX) ? n : 0);
    }

    async function submitInstantResolve() {
        const minutes = parseInt(document.getElementById('duration_minutes').value, 10);
        const payload = {
            equip_id: document.getElementById('equip_id').value,
            tech_name: document.getElementById('tech_name').value,
            action_taken: document.getElementById('action_taken').value,
            duration_minutes: minutes
        };

        if(!payload.equip_id || !payload.tech_name || !payload.action_taken) { 
            openWccAlert(typeof t === 'function' ? t('common.validation_error') : 'Validation Error', typeof t === 'function' ? t('ticket.missing_fields') : 'Please fill all fields!'); return; 
        }

        if (!minutes || minutes < 1 || minutes > QR_MAX) {
            const msg = (typeof t === 'function' ? t('ticket.invalid_duration', { max: QR_MAX }) : 'Choose how long the fix took (1-' + QR_MAX + ' minutes).');
            openWccAlert(typeof t === 'function' ? t('common.validation_error') : 'Validation Error', msg); return;
        }

        const btn = document.getElementById('submitBtn');
        btn.disabled = true;
        btn.innerText = (typeof t === 'function' ? t('ticket.processing') : 'Processing… ⏳');

        try {
            const response = await fetch('/api/submit_instant_resolve.php', { method: 'POST', headers: wccJsonHeaders(), body: JSON.stringify(wccWithCsrf(payload)) });
            const result = await response.json();
            
            if(result.status === 'success') {
                const msg = result.message || (typeof t === 'function' ? t('ticket.instant_logged') : 'Quick Resolve logged successfully!');
                if (typeof showToast === 'function') showToast(msg, 'success');
                openWccAlert(typeof t === 'function' ? t('common.success') : 'Success', msg, '/_rpt/history.php');   /* it is closed at once: Active Tickets never shows it */
            } else {
                const errMsg = result.message || (typeof t === 'function' ? t('ticket.could_not_resolve') : 'Could not save the fix. Please try again.');
                if (typeof showToast === 'function') showToast(errMsg, 'error');
                openWccAlert(typeof t === 'function' ? t('common.error') : 'Error', errMsg);
                btn.disabled = false; btn.innerText = (typeof t === 'function' ? t('ticket.log_close_instantly') : 'Log & Close Instantly');
            }
        } catch (e) {
            const errMsg = (typeof t === 'function' ? t('common.error') : 'Error') + ': ' + e.message;
            if (typeof showToast === 'function') showToast(errMsg, 'error');
            openWccAlert(typeof t === 'function' ? t('common.error') : 'Error', errMsg);
            btn.disabled = false; btn.innerText = (typeof t === 'function' ? t('ticket.log_close_instantly') : 'Log & Close Instantly');
        }
    }
</script>

</body>
</html>