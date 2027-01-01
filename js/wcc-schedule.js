/* Shared master-schedule grid: local month math, chips, plant holidays only. */
(function (global) {
    'use strict';

    var DEFAULT_TYPES = {
        work_day:     { slug: 'work_day',     label: 'Shift 1',      short: 'S1',   chip: 'day',     times: ['06:00', '14:00'] },
        work_night:   { slug: 'work_night',   label: 'Shift 2',      short: 'S2',   chip: 'night',   times: ['14:00', '22:00'] },
        work_central: { slug: 'work_central', label: 'Central',      short: 'CEN',  chip: 'central', times: ['08:00', '16:30'] },
        work:         { slug: 'work',         label: 'Custom hours', short: 'Work', chip: 'day',     times: null },
        pto:          { slug: 'pto',          label: 'PTO',          short: 'PTO',  chip: 'pto',     times: null },
        sick:         { slug: 'sick',         label: 'Sick',         short: 'Sick', chip: 'sick',    times: null },
        custom:       { slug: 'custom',       label: 'Custom leave', short: 'CUS',  chip: 'custom',  times: null },
        holiday:      { slug: 'holiday',      label: 'Holiday',      short: 'Hol',  chip: 'holiday', times: null },
        off:          { slug: 'off',          label: 'Off',          short: 'Off',  chip: 'off',     times: null }
    };
    var DOW = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];
    var WORKISH = { work: 1, work_day: 1, work_night: 1, work_central: 1 };

    function types() {
        return global.WCC_SCHEDULE_TYPES || DEFAULT_TYPES;
    }

    function tSafe(key, fallback) {
        if (typeof global.t === 'function') {
            var v = global.t(key);
            if (v && v !== key) return v;
        }
        return fallback;
    }

    function pad2(n) {
        return String(n).padStart(2, '0');
    }

    function parseYm(ym) {
        var p = String(ym || '').split('-');
        var y = parseInt(p[0], 10);
        var m = parseInt(p[1], 10);
        if (!y || !m || m < 1 || m > 12) return null;
        return { y: y, m: m };
    }

    function formatYm(y, m) {
        return y + '-' + pad2(m);
    }

    function currentYm() {
        var d = new Date();
        return formatYm(d.getFullYear(), d.getMonth() + 1);
    }

    function addMonth(ym, delta) {
        var p = parseYm(ym);
        if (!p) return ym;
        var d = new Date(p.y, p.m - 1 + delta, 1);
        return formatYm(d.getFullYear(), d.getMonth() + 1);
    }

    function ymd(year, month, day) {
        if (year instanceof Date) {
            return formatYm(year.getFullYear(), year.getMonth() + 1) + '-' + pad2(year.getDate());
        }
        return year + '-' + pad2(month) + '-' + pad2(day);
    }

    function daysInMonth(year, month) {
        return new Date(year, month, 0).getDate();
    }

    function hhmm(t) {
        if (!t) return '';
        var m = String(t).match(/^(\d{2}:\d{2})/);
        return m ? m[1] : '';
    }

    function addDaysYmd(dateStr, n) {
        var p = String(dateStr).split('-');
        var d = new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10) + n);
        return ymd(d);
    }

    function parseJson(raw, fallback) {
        if (raw && typeof raw === 'object') return raw;
        try {
            var v = JSON.parse(raw || '');
            return v == null ? fallback : v;
        } catch (e) {
            return fallback;
        }
    }


    function parseHolidayEntries(raw, labelsRaw) {
        var arr = parseJson(raw, []);
        if (!Array.isArray(arr)) arr = [];
        var labels = parseJson(labelsRaw, {});
        if (!labels || typeof labels !== 'object' || Array.isArray(labels)) labels = {};
        var map = {};
        arr.forEach(function (item) {
            var date = '';
            var label = '';
            if (typeof item === 'string') {
                date = item;
            } else if (item && typeof item === 'object') {
                date = item.date || '';
                label = item.label || item.name || item.title || '';
            }
            date = String(date).trim();
            if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return;
            if (!label && labels[date]) label = labels[date];
            if (!map[date] || (label && !map[date])) map[date] = String(label || '').trim();
        });
        Object.keys(labels).forEach(function (date) {
            if (/^\d{4}-\d{2}-\d{2}$/.test(date) && map[date] == null) {
                map[date] = String(labels[date] || '').trim();
            }
        });
        return Object.keys(map).sort().map(function (date) {
            return { date: date, label: map[date] || '' };
        });
    }

    function parseHolidays(raw, labelsRaw) {
        return parseHolidayEntries(raw, labelsRaw).map(function (e) { return e.date; });
    }

    function holidayHover(iso, dayNum, label) {
        var why = String(label || '').trim();
        var ticker = String(dayNum != null ? dayNum : iso);
        if (why) return ticker + ' - ' + why;
        var p = String(iso || '').split('-');
        var d = new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
        if (isNaN(d.getTime())) return ticker;
        var locale = global.WCC_LOCALE || 'en';
        var long;
        try {
            long = d.toLocaleDateString(locale, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
        } catch (e) {
            long = d.toDateString();
        }
        return ticker + ' - ' + long;
    }

    function inferType(shift) {
        if (!shift) return '';
        var type = String(shift.shift_type || '');
        if (type && type !== 'work') return type;
        var st = hhmm(shift.shift_start);
        var en = hhmm(shift.shift_end);
        if (st === '06:00' && en === '14:00') return 'work_day';
        if (st === '14:00' && en === '22:00') return 'work_night';
        if (st === '08:00' && en === '16:30') return 'work_central';
        return type || 'work';
    }

    function compactTime(start, end) {
        var a = hhmm(start);
        var b = hhmm(end);
        if (a && b) return a.slice(0, 2) + '–' + b.slice(0, 2);
        return a || b || '';
    }

    function chipMeta(shift, isWeekend) {
        var type = inferType(shift);
        var cat = types();
        var meta = cat[type] || cat.work;
        var chip = meta.chip;
        if (isWeekend && WORKISH[type]) chip = 'weekend';
        var label = tSafe('schedule.short.' + type, meta.short || meta.label);
        if (type === 'work' || type === 'custom') {
            var times = compactTime(shift && shift.shift_start, shift && shift.shift_end);
            if (times) label = times;
        }
        return { type: type, chip: chip, label: label, meta: meta };
    }

    function hasNote(shift) {
        if (!shift) return false;
        if (shift.has_note) return true;
        return !!(shift.notes && String(shift.notes).trim());
    }

    function noteTitle(shift) {
        if (!shift) return '';
        if (shift.notes && String(shift.notes).trim()) return String(shift.notes).trim();
        if (shift.has_note) return tSafe('schedule.has_note', 'Has a note');
        return '';
    }

    function buildChip(shift, isWeekend) {
        var info = chipMeta(shift, isWeekend);
        var span = document.createElement('span');
        span.className = 'sched-chip chip-' + info.chip;
        span.textContent = info.label;
        if (hasNote(shift)) {
            var dot = document.createElement('span');
            dot.className = 'note-dot';
            dot.setAttribute('aria-hidden', 'true');
            span.appendChild(dot);
        }
        return span;
    }

    function fillTypeSelect(selectEl, opts) {
        opts = opts || {};
        var cat = types();
        var order = ['work_day', 'work_night', 'work_central', 'work', 'pto', 'sick', 'custom', 'holiday', 'off'];
        selectEl.innerHTML = '';
        order.forEach(function (slug) {
            if (slug === 'holiday' && opts.includeHoliday === false) return;
            var row = cat[slug];
            if (!row) return;
            var opt = document.createElement('option');
            opt.value = slug;
            var label = tSafe('schedule.type.' + slug, row.label);
            if (row.times) label += ' (' + row.times[0] + '–' + row.times[1] + ')';
            opt.textContent = label;
            selectEl.appendChild(opt);
        });
    }

    function typeAllowsTimes(type) {
        return type === 'work' || type === 'custom';
    }

    function defaultTimes(type) {
        var row = types()[type];
        return row && row.times ? row.times.slice() : null;
    }

    function postAdmin(payload) {
        payload = payload || {};
        payload.csrf = global.WCC_CSRF || '';
        return fetch('/api/admin_schedule.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': payload.csrf },
            body: JSON.stringify(payload)
        }).then(function (res) {
            return res.json().catch(function () {
                return { status: 'error', message: tSafe('schedule.error.network', 'Could not reach the server.') };
            });
        });
    }

    function renderGrid(opts) {
        var table = opts.table;
        var year = opts.year;
        var month = opts.month;
        var users = Array.isArray(opts.users) ? opts.users : [];
        var shifts = Array.isArray(opts.shifts) ? opts.shifts : [];
        var holidayEntries = parseHolidayEntries(opts.holidays, opts.holidayLabels);
        var holidaySet = {};
        var holidayWhy = {};
        holidayEntries.forEach(function (e) {
            holidaySet[e.date] = true;
            holidayWhy[e.date] = e.label || '';
        });
        var showWeekends = opts.showWeekends !== false && opts.showWeekends !== 0 && opts.showWeekends !== '0';
        var interactive = !!opts.interactive;
        var selectedKeys = opts.selectedKeys || {};
        var onCellClick = typeof opts.onCellClick === 'function' ? opts.onCellClick : null;

        table.textContent = '';

        if (!users.length) {
            var empty = document.createElement('tr');
            var emptyTd = document.createElement('td');
            emptyTd.className = 'sched-empty';
            /* a caller that filtered everyone out says so; an empty roster is the default reading */
            emptyTd.textContent = opts.emptyText ? String(opts.emptyText) : tSafe('schedule.empty', 'No employees on the roster yet.');
            empty.appendChild(emptyTd);
            table.appendChild(empty);
            return;
        }

        var dim = daysInMonth(year, month);
        var today = ymd(new Date());
        var validDays = [];
        var i;
        for (i = 1; i <= dim; i++) {
            var dow = new Date(year, month - 1, i).getDay();
            if (!showWeekends && (dow === 0 || dow === 6)) continue;
            validDays.push({ d: i, dow: dow, iso: ymd(year, month, i) });
        }

        var shiftMap = {};
        users.forEach(function (u) { shiftMap[u.user_id] = {}; });
        shifts.forEach(function (s) {
            if (!shiftMap[s.user_id]) shiftMap[s.user_id] = {};
            shiftMap[s.user_id][s.shift_date] = s;
        });

        var trH = document.createElement('tr');
        var thName = document.createElement('th');
        thName.className = 'sticky-col';
        thName.textContent = tSafe('schedule.employee', 'Employee');
        trH.appendChild(thName);
        validDays.forEach(function (day) {
            var th = document.createElement('th');
            if (holidaySet[day.iso]) th.classList.add('is-holiday');
            if (day.iso === today) th.classList.add('is-today');
            if (day.dow === 0 || day.dow === 6) th.classList.add('is-weekend');
            var num = document.createElement('span');
            num.className = 'day-num';
            num.textContent = String(day.d);
            var wd = document.createElement('span');
            wd.className = 'day-dow';
            /* the weekday in the reader's language (cal.dow_short.*): the fixed English "We" read as the legend's
               old weekend-work code "WE" (UX walkthrough 2026-10-15) and stayed English in every language */
            wd.textContent = tSafe('cal.dow_short.' + day.dow, DOW[day.dow]);
            th.setAttribute('aria-label', String(day.d) + ' ' + tSafe('cal.dow_long.' + day.dow, DOW[day.dow]));
            th.appendChild(num);
            th.appendChild(wd);
            if (holidaySet[day.iso]) th.title = holidayHover(day.iso, day.d, holidayWhy[day.iso]);
            trH.appendChild(th);
        });
        table.appendChild(trH);

        var shiftUsers = users.filter(function (u) { return u.schedule_type !== 'central'; });
        var centralUsers = users.filter(function (u) { return u.schedule_type === 'central'; });

        function groupRow(label) {
            var tr = document.createElement('tr');
            tr.className = 'group-row';
            var td = document.createElement('td');
            td.colSpan = validDays.length + 1;
            td.textContent = label;
            tr.appendChild(td);
            table.appendChild(tr);
        }

        function renderUserRow(u) {
            var tr = document.createElement('tr');
            var nameTd = document.createElement('td');
            nameTd.className = 'sticky-col';
            nameTd.textContent = u.full_name || u.username || ('#' + u.user_id);
            tr.appendChild(nameTd);
            validDays.forEach(function (day) {
                var isWe = day.dow === 0 || day.dow === 6;
                var td = document.createElement('td');
                td.className = 'cell-day';
                if (isWe) td.classList.add('is-weekend');
                if (day.iso === today) td.classList.add('is-today');
                if (holidaySet[day.iso]) {
                    td.classList.add('is-holiday');
                    if (!td.title) td.title = holidayHover(day.iso, day.d, holidayWhy[day.iso]);
                }
                if (interactive) td.classList.add('interactive');
                var key = u.user_id + '_' + day.iso;
                if (selectedKeys[key]) td.classList.add('cell-selected');
                var s = shiftMap[u.user_id] ? shiftMap[u.user_id][day.iso] : null;
                if (s) {
                    td.appendChild(buildChip(s, isWe));
                    var tip = noteTitle(s);
                    if (tip) td.title = tip;
                }
                if (onCellClick) {
                    td.addEventListener('click', function () {
                        onCellClick({
                            user: u,
                            date: day.iso,
                            shift: s,
                            cell: td,
                            key: key,
                            weekend: isWe
                        });
                    });
                }
                tr.appendChild(td);
            });
            table.appendChild(tr);
        }

        if (shiftUsers.length) {
            groupRow(tSafe('schedule.group.shift', 'Shift workers'));
            shiftUsers.forEach(renderUserRow);
        }
        if (centralUsers.length) {
            groupRow(tSafe('schedule.group.central', 'Central / office'));
            centralUsers.forEach(renderUserRow);
        }
    }

    function bindMonthNav(input, onChange) {
        if (!input) return;
        if (!input.value) input.value = currentYm();
        var prev = document.querySelector('[data-sched-month="-1"]');
        var next = document.querySelector('[data-sched-month="1"]');
        var todayBtn = document.querySelector('[data-sched-month="today"]');
        function go(delta) {
            input.value = addMonth(input.value, delta);
            if (typeof onChange === 'function') onChange(input.value);
        }
        if (prev) prev.addEventListener('click', function () { go(-1); });
        if (next) next.addEventListener('click', function () { go(1); });
        if (todayBtn) todayBtn.addEventListener('click', function () {
            input.value = currentYm();
            if (typeof onChange === 'function') onChange(input.value);
        });
        input.addEventListener('change', function () {
            if (typeof onChange === 'function') onChange(input.value);
        });
    }

    global.WccSchedule = {
        types: types,
        parseYm: parseYm,
        formatYm: formatYm,
        currentYm: currentYm,
        addMonth: addMonth,
        ymd: ymd,
        daysInMonth: daysInMonth,
        hhmm: hhmm,
        addDaysYmd: addDaysYmd,
        parseHolidays: parseHolidays,
        parseHolidayEntries: parseHolidayEntries,
        holidayHover: holidayHover,
        inferType: inferType,
        chipMeta: chipMeta,
        buildChip: buildChip,
        fillTypeSelect: fillTypeSelect,
        typeAllowsTimes: typeAllowsTimes,
        defaultTimes: defaultTimes,
        postAdmin: postAdmin,
        renderGrid: renderGrid,
        bindMonthNav: bindMonthNav
    };
})(window);
