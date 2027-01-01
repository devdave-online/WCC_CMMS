/*
 * People & Competence - the optional drawn signature on a signing form.
 *
 * Markup:  <canvas class="pcm-pad" data-target="ID"></canvas> <button type="button" data-pad-clear="ID">
 *          <input type="hidden" id="ID" name="signature_image">
 * The drawing is copied into the hidden field as a PNG data URL when the form is sent - only if something
 * was drawn. The password is what signs; the drawing is the familiar mark beside it, kept with the record.
 */
(function () {
    'use strict';
    function setup(canvas) {
        var target = document.getElementById(canvas.getAttribute('data-target'));
        if (!target) { return; }
        var ctx = canvas.getContext('2d');
        var drawing = false, drawn = false, last = null;
        function size() {
            var r = canvas.getBoundingClientRect();
            canvas.width = Math.max(1, Math.round(r.width));
            canvas.height = Math.max(1, Math.round(r.height));
            ctx.lineWidth = 2.2;
            ctx.lineCap = 'round';
            ctx.strokeStyle = '#111827';
            drawn = false;
            target.value = '';
        }
        function at(e) {
            var r = canvas.getBoundingClientRect();
            return { x: e.clientX - r.left, y: e.clientY - r.top };
        }
        canvas.addEventListener('pointerdown', function (e) {
            drawing = true; last = at(e); canvas.setPointerCapture(e.pointerId); e.preventDefault();
        });
        canvas.addEventListener('pointermove', function (e) {
            if (!drawing) { return; }
            var p = at(e);
            ctx.beginPath(); ctx.moveTo(last.x, last.y); ctx.lineTo(p.x, p.y); ctx.stroke();
            last = p; drawn = true; e.preventDefault();
        });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (t) {
            canvas.addEventListener(t, function () { drawing = false; });
        });
        var clear = document.querySelector('[data-pad-clear="' + target.id + '"]');
        if (clear) { clear.addEventListener('click', function () { ctx.clearRect(0, 0, canvas.width, canvas.height); drawn = false; target.value = ''; }); }
        var form = canvas.closest('form');
        if (form) { form.addEventListener('submit', function () { target.value = drawn ? canvas.toDataURL('image/png') : ''; }); }
        /* a pad inside a closed <details> (the kiosk) measures 0x0 at load: size it when it is opened */
        var det = canvas.closest('details');
        if (det) { det.addEventListener('toggle', function () { if (det.open) { size(); } }); }
        size();
    }
    function init() { document.querySelectorAll('canvas.pcm-pad').forEach(setup); }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
