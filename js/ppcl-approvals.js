/*
 * PPCL - Approvals (_ppcl/approvals.php). Only what a form cannot do: the engineer's signature pad on a request whose
 * set must be signed (X-10 Q7). "Approve" puts the drawing into the form's hidden "signature" field; without a
 * drawing the approval is not sent - the server refuses it as well. Rejecting needs no drawing.
 * The pad is the one of the run page (js/ppcl-execute.js): dark ink on the light pad in both themes.
 */
(function () {
    'use strict';

    function makePad(c) {
        var ctx = c.getContext('2d');
        var pad = { canvas: c, ctx: ctx, drawn: false, w: 0 };
        var drawing = false, last = null;
        function at(e) { var r = c.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top }; }
        c.addEventListener('pointerdown', function (e) { drawing = true; last = at(e); try { c.setPointerCapture(e.pointerId); } catch (x) {} e.preventDefault(); });
        c.addEventListener('pointermove', function (e) {
            if (!drawing) { return; }
            var q = at(e);
            ctx.beginPath(); ctx.moveTo(last.x, last.y); ctx.lineTo(q.x, q.y); ctx.stroke();
            last = q; pad.drawn = true; e.preventDefault();
        });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (t) { c.addEventListener(t, function () { drawing = false; }); });
        return pad;
    }
    /* size the bitmap to the box it is shown in; a closed "Decide" (width 0) waits until it is opened, a drawing is kept */
    function fit(pad) {
        if (pad.drawn) { return; }
        var r = pad.canvas.getBoundingClientRect();
        if (r.width < 2 || Math.abs(r.width - pad.w) <= 1) { return; }
        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        pad.canvas.width = Math.max(1, Math.round(r.width * dpr));
        pad.canvas.height = Math.max(1, Math.round(r.height * dpr));
        pad.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        pad.ctx.lineWidth = 2.4; pad.ctx.lineCap = 'round'; pad.ctx.lineJoin = 'round';
        pad.ctx.strokeStyle = '#111827';
        pad.w = r.width;
    }

    document.querySelectorAll('form.ppcl-ovq-form').forEach(function (form) {
        var c = form.querySelector('canvas.ppcl-ovq-pad');
        if (!c || !c.getContext) { return; }
        var pad = makePad(c);
        var err = form.querySelector('.ppcl-ovq-sigerr');
        var details = form.closest('details');
        if (details) { details.addEventListener('toggle', function () { if (details.open) { requestAnimationFrame(function () { fit(pad); }); } }); }
        window.addEventListener('resize', function () { fit(pad); });
        fit(pad);
        var clear = form.querySelector('.ppcl-ovq-clear');
        if (clear) {
            clear.addEventListener('click', function () {
                pad.ctx.clearRect(0, 0, pad.canvas.width, pad.canvas.height);
                pad.drawn = false;
            });
        }
        form.addEventListener('submit', function (e) {
            var btn = e.submitter;
            if (!btn || btn.value !== 'approve') { return; }
            if (!pad.drawn) {
                e.preventDefault();
                if (err) { err.hidden = false; }
                c.scrollIntoView({ block: 'center', behavior: 'smooth' });
                return;
            }
            if (err) { err.hidden = true; }
            form.querySelector('input[name="signature"]').value = c.toDataURL('image/png');
        });
    });
})();
