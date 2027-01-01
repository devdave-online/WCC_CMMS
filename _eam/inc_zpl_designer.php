<?php 

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/../inc/partial_only.php'; ?>
<style nonce="<?= WCC_CN ?>">
.zpl-designer {
    background: var(--panel-bg);
    border: 1px solid var(--panel-border);
    border-radius: 8px;
    padding: 15px;
    margin-top: 15px;
}
.zpl-designer h4 {
    margin-top: 0;
    color: var(--text-accent);
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.zpl-probe {
    display: flex;
    align-items: center;
    gap: 8px;
    font-weight: 500;
    font-size: 0.78em;
    color: var(--text-secondary);
}
.zpl-probe input[type="number"] {
    width: 64px;
    padding: 3px 6px;
    margin: 0 !important;
}
.zpl-probe-status { font-weight: 700; }
.zpl-probe-status.ok { color: #059669; }
.zpl-probe-status.warn { color: #d97706; }
.zpl-probe-status.bad { color: #dc2626; }
.zpl-prev-probe {
    position: absolute;
    outline: 1px dashed #dc2626;
    background: rgba(220, 38, 38, 0.08);
    color: #b91c1c;
    font-family: monospace;
    line-height: 1.05;
    overflow: hidden;
    pointer-events: none;
    white-space: pre-wrap;
    word-break: break-all;
}
.zpl-grid-4 { display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 10px; }
/* Preview Sandbox */
.zpl-preview-wrapper {
    background: #e5e7eb; /* light gray background to contrast the white label */
    padding: 20px;
    border-radius: 8px;
    margin-bottom: 8px;
    overflow: hidden;
    display: flex;
    justify-content: center;
}
.zpl-preview-sizer { flex: none; direction: ltr; }
.zpl-preview-canvas {
    background: #fff;
    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
    position: relative;
    /* Label size defaults to 50x25mm ≈ 400x200 dots */
    width: 400px;
    height: 200px;
    transform-origin: top left;
}
/* Preview elements */
.zpl-el { position: absolute; cursor: move; touch-action: none; user-select: none; -webkit-user-select: none; box-sizing: border-box; }
.zpl-el:hover { outline: calc(1px * var(--zpl-inv, 1)) dashed #64748b; outline-offset: calc(2px * var(--zpl-inv, 1)); }
.zpl-el:focus, .zpl-el.is-selected { outline: calc(2px * var(--zpl-inv, 1)) solid #1d4ed8; outline-offset: calc(2px * var(--zpl-inv, 1)); z-index: 2; }
.zpl-el.is-outside { outline: calc(2px * var(--zpl-inv, 1)) dashed #b91c1c; outline-offset: 0; }
.zpl-el-grip { position: absolute; right: 0; bottom: 0; display: none; width: 14px; height: 14px; background: #1d4ed8; border: 2px solid #fff; border-radius: 3px; cursor: nwse-resize; touch-action: none; transform: translate(50%, 50%) scale(var(--zpl-inv, 1)); }   /* --zpl-inv: as large on screen whatever the scale */
.zpl-el::before { content: ""; position: absolute; inset: calc(-5px * var(--zpl-inv, 1)); }
.zpl-el-grip::after { content: ""; position: absolute; inset: -9px; }   /* a finger needs more than the square shows */
.zpl-el:hover .zpl-el-grip, .zpl-el:focus .zpl-el-grip, .zpl-el.is-selected .zpl-el-grip { display: block; }
.zpl-prev-logo { background: #cbd5e1 center / 100% 100% no-repeat; display: flex; align-items: center; justify-content: center; font-size: 10px; color: #475569; }
.zpl-prev-logo.has-image { background-color: transparent; }
.zpl-prev-qr { background: url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="3 3 18 18"><path fill="black" d="M3 3h8v8H3V3zm2 2v4h4V5H5zm8-2h8v8h-8V3zm2 2v4h4V5h-4zM3 13h8v8H3v-8zm2 2v4h4v-4H5zm13-2h3v3h-3v-3zm-2 2h3v3h-3v-3zm-2 2h3v3h-3v-3zm4 2h3v3h-3v-3z"/></svg>') no-repeat center center; background-size: contain; }
.zpl-prev-line { position: absolute; color: #000; font-family: "Arial Narrow", Arial, "Liberation Sans", sans-serif; font-weight: 700; line-height: 1; white-space: pre; transform-origin: 0 0; pointer-events: auto; }
.zpl-prev-line::before { content: ""; position: absolute; inset: calc(-5px * var(--zpl-inv, 1)); }
.zpl-prev-text { pointer-events: none; }   /* its letters are taken hold of, not its empty box: a logo the text flows around stays in reach */
.zpl-prev-text .zpl-el-grip { pointer-events: auto; }
.zpl-prev-text.has-box { box-shadow: 0 0 0 1px rgba(100, 116, 139, 0.35); }
.zpl-hint, .zpl-hud { margin: 0 0 6px; font-size: 0.82em; color: var(--text-secondary); }
.zpl-hud { min-height: 1.4em; font-variant-numeric: tabular-nums; }
.zpl-outside:empty { display: none; }
.zpl-outside { margin: 0 0 14px; padding: 8px 12px; border-radius: 8px; background: var(--warning-bg); border: 1px solid var(--warning-border); color: var(--text-primary); font-size: 0.88em; }
.zpl-outside div { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px 12px; padding: 3px 0; }
.zpl-designer .zpl-outside button { width: auto; margin: 0; }
.zpl-flow { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; margin-top: 10px; }
.zpl-flow label { display: inline-flex; align-items: center; gap: 5px; margin: 0; }
.zpl-flow input[type="number"] { width: 72px; margin: 0; }
.zpl-designer input[type="checkbox"] { width: auto; margin: 0; flex: none; }
.zpl-field-row input.is-idle, #tab_footer input.is-idle { opacity: 0.55; }

/* Tabs */
.zpl-tabs {
    display: flex;
    gap: 5px;
    align-items: center;
    flex-wrap: wrap;
    border-bottom: 2px solid var(--panel-border);
    margin-bottom: 15px;
    padding-bottom: 6px;
}
.zpl-tab {
    padding: 8px 16px;
    cursor: pointer;
    background: transparent;
    border: none;
    color: var(--text-secondary);
    font-weight: 500;
    border-bottom: 2px solid transparent;
    margin-bottom: -2px;
    width: auto !important;
    margin-top: 0 !important;
}
.zpl-tab.active {
    color: var(--primary);
    border-bottom-color: var(--primary);
}
.zpl-justify {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    width: 228px;
    margin-left: auto;
    margin-bottom: 0;
    gap: 0;
}
.zpl-justify .zpl-j-wide { grid-column: 1 / -1; }
.zpl-justify button {
    padding: 7px 10px;
    font-size: 0.78em;
    font-weight: 700;
    letter-spacing: 0.02em;
    border: 1px solid var(--panel-border);
    background: var(--panel-bg);
    color: var(--text-secondary);
    cursor: pointer;
    width: 100% !important;
    margin-top: 0 !important;
    line-height: 1.2;
    border-radius: 0;
}
.zpl-justify .zpl-j-wide { border-radius: 0; }
.zpl-justify button:hover { color: var(--text-primary); background: rgba(255,255,255,0.06); }
.zpl-justify button.active {
    background: var(--primary, #0f766e);
    color: #fff;
    border-color: var(--primary, #0f766e);
}
.zpl-section { display: none; }
.zpl-section.active { display: block; }

.zpl-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.zpl-grid-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; }

.zpl-field-row {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    align-items: flex-end;
    margin-bottom: 8px;
    padding: 8px;
    border: 1px solid var(--panel-border);
    border-radius: 8px;
}
.zpl-field-row.is-selected { border-color: var(--accent, #1d4ed8); }
.zpl-field-row .zpl-field-cell {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
    margin: 0;
    flex: 0 0 auto;
}
.zpl-field-row .zpl-c-num { flex: 0 1 66px; }
.zpl-field-row .zpl-c-text { flex: 1 1 96px; }
.zpl-field-row .zpl-c-wide { flex: 2 1 130px; }
.zpl-col-lbl {
    font-size: 0.68em;
    font-weight: 600;
    color: var(--text-muted);
    line-height: 1.15;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.zpl-field-row input,
.zpl-field-row select {
    width: 100%;
    margin-top: 0 !important;
    margin-bottom: 0 !important;
}
.zpl-remove-btn { background: #ef4444; color: white; border: none; border-radius: 4px; cursor: pointer; padding: 6px; width: auto !important; margin-top: 0 !important; }
.zf-justify { display: inline-flex; }
.zf-justify button {
    padding: 4px 7px;
    font-size: 0.7em;
    font-weight: 700;
    border: 1px solid var(--panel-border);
    background: var(--panel-bg);
    color: var(--text-secondary);
    cursor: pointer;
    width: auto !important;
    margin-top: 0 !important;
    line-height: 1;
}
.zf-justify button + button { border-left: none; }
.zf-justify button:first-child { border-radius: 5px 0 0 5px; }
.zf-justify button:last-child { border-radius: 0 5px 5px 0; }
.zf-justify button.active {
    background: var(--primary, #0f766e);
    color: #fff;
    border-color: var(--primary, #0f766e);
}
.zf-fit-logo {
    padding: 4px 7px;
    font-size: 0.78em;
    font-weight: 700;
    border: 1px solid var(--panel-border);
    background: var(--panel-bg);
    color: var(--text-secondary);
    border-radius: 5px;
    cursor: pointer;
    width: auto !important;
    margin-top: 0 !important;
    line-height: 1;
}
.zf-fit-logo.active {
    background: var(--primary, #0f766e);
    color: #fff;
    border-color: var(--primary, #0f766e);
}

@media (max-width: 768px) {
    .zpl-designer { padding: 10px; }
    .zpl-preview-wrapper { padding: 14px; }
    .zpl-designer .zpl-grid-2, .zpl-designer .zpl-grid-3, .zpl-designer .zpl-grid-4 { grid-template-columns: 1fr 1fr; align-items: end; }
    #tab_footer > .zpl-grid-2 { grid-template-columns: 1fr; }
    .zpl-justify { margin-left: 0; }
}

/* Loader */
.zpl-loader {
    display: inline-block;
    width: 16px;
    height: 16px;
    border: 2px solid rgba(13, 148, 136, 0.3);
    border-radius: 50%;
    border-top-color: #0f766e;
    animation: zpl-spin 1s ease-in-out infinite;
    vertical-align: middle;
    margin-right: 6px;
}
@keyframes zpl-spin {
    to { transform: rotate(360deg); }
}
</style>

<div class="zpl-designer" id="zplDesignerBlock" data-cn="<?= WCC_CN ?>" data-css="display:none;">
    <h4>
        <?= __e('eam.inc_zpl_designer.title') ?>
        <span class="zpl-probe" title="<?= __e('eam.inc_zpl_designer.probe_hint') ?>">
            <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex;align-items:center;gap:4px;margin:0;">
                <?= __e('eam.inc_zpl_designer.chars') ?>
                <input type="number" id="zpl_probe_n" min="1" max="200" value="40" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()">
            </label>
            <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex;align-items:center;gap:4px;margin:0;">
                <input type="checkbox" id="zpl_probe_all" data-cn="<?= WCC_CN ?>" data-on-change="renderZplPreview()" data-css="width:auto;margin:0;"> <?= __e('eam.inc_zpl_designer.all_fields') ?>
            </label>
            <button type="button" class="zf-fit-logo" id="zpl_probe_toggle" aria-pressed="false" title="<?= __e('eam.inc_zpl_designer.toggle_overlay') ?>" data-cn="<?= WCC_CN ?>" data-on-click="zplToggleProbe()"><?= __e('eam.inc_zpl_designer.off') ?></button>
            <span id="zpl_probe_status" class="zpl-probe-status"></span>
        </span>
    </h4>
    
    <!-- Preview Sandbox -->
    <div class="zpl-preview-wrapper" id="zplPreviewWrap">
        <div class="zpl-preview-sizer" id="zplPreviewSizer">
            <div class="zpl-preview-canvas" id="zplPreviewCanvas" role="group" aria-label="<?= __e('eam.inc_zpl_designer.preview') ?>" aria-describedby="zplHint"><!-- js/label-designer.js --></div>
        </div>
    </div>
    <p class="zpl-hint" id="zplHint"><?= __e('eam.inc_zpl_designer.hint') ?></p>
    <p class="zpl-hud" id="zplHud" role="status"></p>
    <div class="zpl-outside" id="zplOutside" role="status"></div>

    <!-- Configuration Tabs -->
    <div class="zpl-tabs">
        <button type="button" class="zpl-tab active" data-cn="<?= WCC_CN ?>" data-on-click="zplSwitchTab('tab_logo', this)">🖼️ <?= __e('eam.inc_zpl_designer.tab_logo') ?></button>
        <button type="button" class="zpl-tab" data-cn="<?= WCC_CN ?>" data-on-click="zplSwitchTab('tab_qr', this)">🔳 <?= __e('eam.inc_zpl_designer.tab_qr') ?></button>
        <button type="button" class="zpl-tab" data-cn="<?= WCC_CN ?>" data-on-click="zplSwitchTab('tab_fields', this)">📝 <?= __e('eam.inc_zpl_designer.tab_fields') ?></button>
        <button type="button" class="zpl-tab" data-cn="<?= WCC_CN ?>" data-on-click="zplSwitchTab('tab_footer', this)">📜 <?= __e('eam.inc_zpl_designer.tab_footer') ?></button>
        <div class="zpl-justify" role="group" aria-label="<?= __e('eam.inc_zpl_designer.justify') ?>">
            <button type="button" class="zpl-j-wide" data-valign="top" title="<?= __e('eam.inc_zpl_designer.align_top') ?>" data-cn="<?= WCC_CN ?>" data-on-click="zplVJustify('top')">⇑ <?= __e('eam.inc_zpl_designer.top') ?></button>
            <button type="button" data-align="left" title="<?= __e('eam.inc_zpl_designer.align_left') ?>" data-cn="<?= WCC_CN ?>" data-on-click="zplJustify('left')">⟸ <?= __e('eam.inc_zpl_designer.left') ?></button>
            <button type="button" data-align="center" title="<?= __e('eam.inc_zpl_designer.align_center') ?>" data-cn="<?= WCC_CN ?>" data-on-click="zplJustify('center')">⇔ <?= __e('eam.inc_zpl_designer.center') ?></button>
            <button type="button" data-align="right" title="<?= __e('eam.inc_zpl_designer.align_right') ?>" data-cn="<?= WCC_CN ?>" data-on-click="zplJustify('right')"><?= __e('eam.inc_zpl_designer.right') ?> ⟹</button>
            <button type="button" class="zpl-j-wide" data-valign="bottom" title="<?= __e('eam.inc_zpl_designer.align_bottom') ?>" data-cn="<?= WCC_CN ?>" data-on-click="zplVJustify('bottom')">⇓ <?= __e('eam.inc_zpl_designer.bottom') ?></button>
        </div>
    </div>

    <div id="tab_logo" class="zpl-section active">
        <div class="zpl-grid-4">
            <div>
                <label for="zpl_logo_file"><?= __e('eam.inc_zpl_designer.upload_logo_png_jpg') ?></label>
                <input type="file" id="zpl_logo_file" accept="image/png, image/jpeg" data-cn="<?= WCC_CN ?>" data-on-change="zplUploadLogo(this)">
            </div>
            <div><label for="zpl_logo_target_w"><?= __e('eam.inc_zpl_designer.target_width_dots') ?></label><input type="number" id="zpl_logo_target_w" value="400" data-cn="<?= WCC_CN ?>" data-on-change="zplReconvertLogo()"></div>
            <div><label for="zpl_logo_x"><?= __e('eam.inc_zpl_designer.x_position_dots') ?></label><input type="number" id="zpl_logo_x" value="10" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></div>
            <div><label for="zpl_logo_y"><?= __e('eam.inc_zpl_designer.y_position_dots') ?></label><input type="number" id="zpl_logo_y" value="10" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></div>
        </div>
        <div id="zpl_logo_preview" data-cn="<?= WCC_CN ?>" data-css="margin-top:10px; font-size:0.85em; color:var(--text-secondary);"><?= __e('eam.inc_zpl_designer.no_logo_uploaded') ?></div>
        <div class="zpl-flow">
            <label><input type="checkbox" id="zpl_logo_flow" data-cn="<?= WCC_CN ?>" data-on-change="renderZplPreview()"> <?= __e('eam.inc_zpl_designer.flow_logo') ?></label>
            <label><?= __e('eam.inc_zpl_designer.flow_margin') ?> <input type="number" id="zpl_logo_margin" min="0" max="200" value="12" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></label>
        </div>
        <input type="hidden" id="zpl_logo_hex" value="">
        <input type="hidden" id="zpl_logo_tb" value="">
        <input type="hidden" id="zpl_logo_bpr" value="">
        <input type="hidden" id="zpl_logo_w" value="100">
        <input type="hidden" id="zpl_logo_h" value="50">
        <input type="hidden" id="zpl_logo_rotate" value="0">
        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:12px; display:flex; gap:16px; flex-wrap:wrap; align-items:center;">
            <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:5px;"><input type="checkbox" id="zpl_logo_enabled" checked data-cn="<?= WCC_CN ?>" data-on-change="renderZplPreview()"> <?= __e('eam.inc_zpl_designer.enable_logo') ?></label>
            <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:5px;"><input type="checkbox" id="zpl_logo_reserve" data-cn="<?= WCC_CN ?>" data-on-change="renderZplPreview()"> <?= __e('eam.inc_zpl_designer.logo_in_justify') ?></label>
            <span data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px;">
                <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.85em;"><?= __e('eam.inc_zpl_designer.rotate') ?></span>
                <button type="button" class="zf-fit-logo" data-cn="<?= WCC_CN ?>" data-on-click="zplRotateLogo(-90)" title="<?= __e('eam.inc_zpl_designer.rotate_left_90') ?>">⟲</button>
                <span id="zpl_logo_rotate_lbl" data-cn="<?= WCC_CN ?>" data-css="min-width:36px; text-align:center; font-weight:700;">0°</span>
                <button type="button" class="zf-fit-logo" data-cn="<?= WCC_CN ?>" data-on-click="zplRotateLogo(90)" title="<?= __e('eam.inc_zpl_designer.rotate_right_90') ?>">⟳</button>
            </span>
        </div>
    </div>

    <div id="tab_qr" class="zpl-section">
        <div class="zpl-grid-3">
            <div><label for="zpl_qr_x"><?= __e('eam.inc_zpl_designer.x_position_dots') ?></label><input type="number" id="zpl_qr_x" value="300" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></div>
            <div><label for="zpl_qr_y"><?= __e('eam.inc_zpl_designer.y_position_dots') ?></label><input type="number" id="zpl_qr_y" value="10" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></div>
            <div><label for="zpl_qr_size"><?= __e('eam.inc_zpl_designer.size_scale_1_10') ?></label><input type="number" id="zpl_qr_size" min="1" max="10" value="4" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></div>
        </div>
        <label data-cn="<?= WCC_CN ?>" data-css="margin-top:10px; display:inline-flex; align-items:center; gap:5px;"><input type="checkbox" id="zpl_qr_enabled" checked data-cn="<?= WCC_CN ?>" data-on-change="renderZplPreview()"> <?= __e('eam.inc_zpl_designer.enable_qr') ?></label>
        <div class="zpl-flow">
            <label><input type="checkbox" id="zpl_qr_flow" data-cn="<?= WCC_CN ?>" data-on-change="renderZplPreview()"> <?= __e('eam.inc_zpl_designer.flow_qr') ?></label>
            <label><?= __e('eam.inc_zpl_designer.flow_margin') ?> <input type="number" id="zpl_qr_margin" min="0" max="200" value="12" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></label>
        </div>
    </div>

    <div id="tab_fields" class="zpl-section">
        <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:10px; display:flex; justify-content:flex-end;">
            <button type="button" class="pill-btn pill-primary" data-cn="<?= WCC_CN ?>" data-on-click="zplAddField()">+ <?= __e('eam.inc_zpl_designer.add_field') ?></button>
        </div>
        <div id="zpl_fields_container">
            <!-- Dynamic rows inserted here -->
        </div>
    </div>

    <div id="tab_footer" class="zpl-section">
        <div class="zpl-grid-2">
            <div>
                <label for="zpl_footer_text"><?= __e('eam.inc_zpl_designer.text_content_newlines_supported') ?></label>
                <textarea id="zpl_footer_text" rows="3" data-cn="<?= WCC_CN ?>" data-css="width:100%;" data-on-input="renderZplPreview()"></textarea>
            </div>
            <div class="zpl-grid-2">
                <div><label for="zpl_footer_x"><?= __e('eam.inc_zpl_designer.x_pos') ?></label><input type="number" id="zpl_footer_x" value="10" data-cn="<?= WCC_CN ?>" data-on-input="zplFooterBox(true)"></div>
                <div><label for="zpl_footer_y"><?= __e('eam.inc_zpl_designer.y_pos') ?></label><input type="number" id="zpl_footer_y" value="160" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></div>
                <div><label for="zpl_footer_size"><?= __e('eam.inc_zpl_designer.font_size') ?></label><input type="number" id="zpl_footer_size" value="20" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></div>
                <div><label for="zpl_footer_w"><?= __e('eam.inc_zpl_designer.max_width') ?></label><input type="number" id="zpl_footer_w" value="380" data-cn="<?= WCC_CN ?>" data-on-input="zplFooterBox(true)"></div>
            </div>
        </div>
        <input type="hidden" id="zpl_footer_align" value="center">
        <div class="zpl-flow">
            <label><input type="checkbox" id="zpl_footer_box" data-cn="<?= WCC_CN ?>" data-on-change="zplFooterBox(this.checked)"> <?= __e('eam.inc_zpl_designer.own_box_footer') ?></label>
        </div>
        <label data-cn="<?= WCC_CN ?>" data-css="margin-top:10px; display:inline-flex; align-items:center; gap:5px;"><input type="checkbox" id="zpl_footer_enabled" checked data-cn="<?= WCC_CN ?>" data-on-change="renderZplPreview()"> <?= __e('eam.inc_zpl_designer.enable_footer') ?></label>
    </div>
</div>

<?php /* the preview draws the code as large as the longest one of the register needs; the including page gives it */ ?>
<script nonce="<?= WCC_CN ?>">window.WCC_ZPL_SAMPLE_CODE = <?= json_encode(($zpl_sample_code ?? '') !== '' ? (string)$zpl_sample_code : '00000000-0000-0000-0000-000000000000', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= wcc_asset('/js/label-flow.js') ?>"></script>
<script src="<?= wcc_asset('/js/label-designer.js') ?>"></script>
<script nonce="<?= WCC_CN ?>">
const ZPL_SOURCES = window.WCC_ZPL_SOURCES || [
    {val: 'equip_name', label: <?= __js('eam.inc_zpl_designer.src_equip_name') ?>},
    {val: 'oem_model', label: <?= __js('eam.inc_zpl_designer.src_oem_model') ?>},
    {val: 'oem_serial', label: <?= __js('eam.inc_zpl_designer.src_oem_serial') ?>},
    {val: 'asset_uuid', label: <?= __js('eam.inc_zpl_designer.src_asset_uuid') ?>},
    {val: 'custom:Power', label: <?= __js('eam.inc_zpl_designer.src_custom_power') ?>},
    {val: 'custom:Input', label: <?= __js('eam.inc_zpl_designer.src_custom_input') ?>},
    {val: 'workshop_name', label: <?= __js('eam.inc_zpl_designer.src_workshop_name') ?>}, 
    {val: 'line_name', label: <?= __js('eam.inc_zpl_designer.src_line_name') ?>},
    {val: 'plant_name', label: <?= __js('eam.inc_zpl_designer.src_plant_name') ?>},
];

function zplSwitchTab(tabId, btn) {
    document.querySelectorAll('.zpl-tab').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.zpl-section').forEach(s => s.classList.remove('active'));
    btn.classList.add('active');
    document.getElementById(tabId).classList.add('active');
    zplSyncJustifyButtons();
}

function zplLabelDots() {
    return Math.max(1, wccLabelFlow.dots(parseFloat(document.getElementById('ls_label_w').value || 50.8), zplDpi()));
}
function zplActiveTabId() {
    const s = document.querySelector('.zpl-section.active');
    return s ? s.id : '';
}
function zplXFor(align, elemW, labelW) {
    const pad = 10;
    const w = Math.max(1, parseInt(elemW, 10) || 0);
    if (align === 'left') return pad;
    if (align === 'right') return Math.max(0, labelW - w - pad);
    return Math.max(0, Math.round((labelW - w) / 2));
}
function zplSetJustifyActive(align) {
    document.querySelectorAll('.zpl-justify [data-align]').forEach(b => {
        b.classList.toggle('active', !!align && b.dataset.align === align);
    });
}
function zplSetVJustifyActive(valign) {
    document.querySelectorAll('.zpl-justify [data-valign]').forEach(b => {
        b.classList.toggle('active', !!valign && b.dataset.valign === valign);
    });
}
function zplLabelDotsH() {
    return Math.max(1, wccLabelFlow.dots(parseFloat(document.getElementById('ls_label_h').value || 25.4), zplDpi()));
}
function zplYFor(valign, elemH, labelH) {
    const pad = 10;
    const h = Math.max(1, parseInt(elemH, 10) || 0);
    if (valign === 'top') return pad;
    if (valign === 'bottom') return Math.max(0, labelH - h - pad);
    return Math.max(0, Math.round((labelH - h) / 2));
}
function zplInferAlign(x, elemW, labelW) {
    const left = zplXFor('left', elemW, labelW);
    const center = zplXFor('center', elemW, labelW);
    const right = zplXFor('right', elemW, labelW);
    const dL = Math.abs(x - left), dC = Math.abs(x - center), dR = Math.abs(x - right);
    if (dC <= dL && dC <= dR) return 'center';
    if (dR <= dL) return 'right';
    return 'left';
}
function zplFieldSampleWidth(row) {
    const fs = parseInt(row.querySelector('.zf-font').value, 10) || 24;
    const pre = (row.querySelector('.zf-prefix').value || '');
    return Math.max(40, Math.round((pre.length + 12) * fs * 0.55));
}
function zplSyncJustifyButtons() {
    const labelW = zplLabelDots();
    const tab = zplActiveTabId();
    let align = 'left';
    if (tab === 'tab_logo') {
        const hasHex = document.getElementById('zpl_logo_hex').value !== '';
        const lw = hasHex ? (parseInt(document.getElementById('zpl_logo_w').value, 10) || 100) : 100;
        align = zplInferAlign(parseInt(document.getElementById('zpl_logo_x').value, 10) || 0, lw, labelW);
    } else if (tab === 'tab_qr') {
        const qsize = zplCodeDots();
        align = zplInferAlign(parseInt(document.getElementById('zpl_qr_x').value, 10) || 0, qsize, labelW);
    } else if (tab === 'tab_fields') {
        const aligns = [...document.querySelectorAll('.zpl-field-row')].map(r => r.dataset.align || 'left');
        const same = aligns.length && aligns.every(a => a === aligns[0]);
        align = same ? aligns[0] : '';
        document.querySelectorAll('.zpl-field-row').forEach(zplPaintFieldJustify);
    } else if (tab === 'tab_footer') {
        align = document.getElementById('zpl_footer_align').value || zplInferAlign(
            parseInt(document.getElementById('zpl_footer_x').value, 10) || 0,
            parseInt(document.getElementById('zpl_footer_w').value, 10) || labelW - 20,
            labelW
        );
    }
    zplSetJustifyActive(align);
}
/* the strip a text without its own box gets: the whole label, or what the logo leaves */
function zplTextBlock(fitLogo, textY, textH) {
    const a = wccLabelFlow.strip(zplLabelDots(), zplPad(), zplLayout(), fitLogo, textY == null ? 0 : textY, textH == null ? 0 : textH);
    return { origin: a[0], blockW: a[1] };
}
function zplApplyFieldAlign(row, align) {
    const fit = row.dataset.fitLogo === '1';
    const fs = parseInt(row.querySelector('.zf-font').value, 10) || 24;
    const fy = parseInt(row.querySelector('.zf-y').value, 10) || 0;
    const ov = (row.querySelector('.zf-overflow') && row.querySelector('.zf-overflow').value) || 'wrap';
    row.dataset.align = align;
    if (row.dataset.box === '1') { zplPaintFieldJustify(row); return; }
    const block = zplTextBlock(fit, fy, ov === 'wrap' ? fs * 2 : fs);
    row.dataset.maxWidth = String(block.blockW);
    const x = row.querySelector('.zf-x');
    // Always the leftover strip (after logo). L/C/R is done inside that strip.
    if (x) x.value = block.origin;
    if (align === 'center') {
        const single = document.querySelectorAll('.zpl-field-row').length === 1;
        const blockH = (ov === 'wrap' && single) ? Math.round(fs * 2.15) : fs;
        const y = row.querySelector('.zf-y');
        if (y) y.value = zplYFor('middle', blockH, zplLabelDotsH());
        row.dataset.valign = 'middle';
    }
    zplPaintFieldJustify(row);
}
function zplClearJustify() {
    document.querySelectorAll('.zpl-field-row').forEach(row => {
        row.dataset.align = '';
        row.dataset.valign = '';
        zplPaintFieldJustify(row);
    });
    const foot = document.getElementById('zpl_footer_align');
    if (foot) foot.value = '';
    zplSetJustifyActive('');
    zplSetVJustifyActive('');
    renderZplPreview();
}
function zplPaintFieldJustify(row) {
    const align = row.dataset.align || '';
    row.querySelectorAll('.zf-justify button').forEach(b => {
        b.classList.toggle('active', !!align && b.dataset.align === align);
    });
    const fitBtn = row.querySelector('.zf-fit-logo');
    if (fitBtn) fitBtn.classList.toggle('active', row.dataset.fitLogo === '1');
    zplPaintBox(row);
}
function zplToggleFitLogo(btn) {
    const row = btn.closest('.zpl-field-row');
    if (!row) return;
    row.dataset.fitLogo = row.dataset.fitLogo === '1' ? '0' : '1';
    zplApplyFieldAlign(row, row.dataset.align || 'left');
    renderZplPreview();
}
function zplJustifyField(btn, align) {
    const row = btn.closest('.zpl-field-row');
    if (!row) return;
    if (align === 'center' && row.dataset.align === 'center') {
        row.dataset.align = '';
        row.dataset.valign = '';
        zplPaintFieldJustify(row);
        zplSyncJustifyButtons();
        renderZplPreview();
        return;
    }
    zplApplyFieldAlign(row, align);
    zplSyncJustifyButtons();
    renderZplPreview();
}
function zplJustify(align) {
    if (align === 'center') {
        const mid = document.querySelector('.zpl-justify [data-align="center"]');
        if (mid && mid.classList.contains('active')) {
            zplClearJustify();
            return;
        }
    }
    const labelW = zplLabelDots();
    const tab = zplActiveTabId();
    if (tab === 'tab_logo') {
        const hasHex = document.getElementById('zpl_logo_hex').value !== '';
        const lw = hasHex ? (parseInt(document.getElementById('zpl_logo_w').value, 10) || 100) : 100;
        const lh = hasHex ? (parseInt(document.getElementById('zpl_logo_h').value, 10) || 50) : 50;
        document.getElementById('zpl_logo_x').value = zplXFor(align, lw, labelW);
        if (align === 'center') document.getElementById('zpl_logo_y').value = zplYFor('middle', lh, zplLabelDotsH());
    } else if (tab === 'tab_qr') {
        const qsize = zplCodeDots();
        document.getElementById('zpl_qr_x').value = zplXFor(align, qsize, labelW);
        if (align === 'center') document.getElementById('zpl_qr_y').value = zplYFor('middle', qsize, zplLabelDotsH());
    } else if (tab === 'tab_fields') {
        document.querySelectorAll('.zpl-field-row').forEach(row => zplApplyFieldAlign(row, align));
    } else if (tab === 'tab_footer' && document.getElementById('zpl_footer_box').checked) {
        document.getElementById('zpl_footer_align').value = align;
    } else if (tab === 'tab_footer') {
        const block = zplTextBlock(false);
        document.getElementById('zpl_footer_x').value = block.origin;
        document.getElementById('zpl_footer_w').value = block.blockW;
        document.getElementById('zpl_footer_align').value = align;
        if (align === 'center') {
            const fs = parseInt(document.getElementById('zpl_footer_size').value, 10) || 20;
            document.getElementById('zpl_footer_y').value = zplYFor('middle', fs, zplLabelDotsH());
        }
    }
    zplSetJustifyActive(align);
    if (align === 'center') zplSetVJustifyActive('');
    renderZplPreview();
}
function zplVJustify(valign) {
    const labelH = zplLabelDotsH();
    const tab = zplActiveTabId();
    if (tab === 'tab_logo') {
        const hasHex = document.getElementById('zpl_logo_hex').value !== '';
        const lh = hasHex ? (parseInt(document.getElementById('zpl_logo_h').value, 10) || 50) : 50;
        document.getElementById('zpl_logo_y').value = zplYFor(valign, lh, labelH);
    } else if (tab === 'tab_qr') {
        const qsize = zplCodeDots();
        document.getElementById('zpl_qr_y').value = zplYFor(valign, qsize, labelH);
    } else if (tab === 'tab_fields') {
        const rows = [...document.querySelectorAll('.zpl-field-row')];
        if (rows.length === 1) {
            const fs = parseInt(rows[0].querySelector('.zf-font').value, 10) || 24;
            const ov = (rows[0].querySelector('.zf-overflow') && rows[0].querySelector('.zf-overflow').value) || 'wrap';
            const blockH = (ov === 'wrap') ? Math.round(fs * 2.15) : fs;
            rows[0].querySelector('.zf-y').value = zplYFor(valign, blockH, labelH);
            rows[0].dataset.valign = valign;
        } else {
            rows.forEach(row => {
                const fs = parseInt(row.querySelector('.zf-font').value, 10) || 24;
                row.querySelector('.zf-y').value = zplYFor(valign, fs, labelH);
                row.dataset.valign = valign;
            });
        }
    } else if (tab === 'tab_footer') {
        const fs = parseInt(document.getElementById('zpl_footer_size').value, 10) || 20;
        document.getElementById('zpl_footer_y').value = zplYFor(valign, fs, labelH);
    }
    zplSetVJustifyActive(valign);
    renderZplPreview();
}


let zplProbeOn = false;
function zplToggleProbe() {
    zplProbeOn = !zplProbeOn;
    const b = document.getElementById('zpl_probe_toggle');
    if (b) {
        b.classList.toggle('active', zplProbeOn);
        b.setAttribute('aria-pressed', zplProbeOn ? 'true' : 'false');
        b.textContent = t(zplProbeOn ? 'eam.inc_zpl_designer.on' : 'eam.inc_zpl_designer.off');
    }
    const st = document.getElementById('zpl_probe_status');
    if (!zplProbeOn && st) {
        st.textContent = '';
        st.className = 'zpl-probe-status';
    }
    renderZplPreview();
}
function zplFieldSampleLen(row) {
    const pre = (row.querySelector('.zf-prefix') && row.querySelector('.zf-prefix').value) || '';
    return pre.length + 16;
}
function zplRenderLengthProbe(canvas, cw, ch) {
    const st = document.getElementById('zpl_probe_status');
    if (!zplProbeOn || !st) return;
    let n = parseInt((document.getElementById('zpl_probe_n') || {}).value, 10) || 40;
    if (document.getElementById('zpl_probe_all') && document.getElementById('zpl_probe_all').checked) {
        let max = 0;
        document.querySelectorAll('.zpl-field-row').forEach(row => {
            max = Math.max(max, zplFieldSampleLen(row));
        });
        const foot = (document.getElementById('zpl_footer_text') || {}).value || '';
        max = Math.max(max, String(foot).replace(/\n/g, '').length);
        if (max > 0) {
            n = max;
            document.getElementById('zpl_probe_n').value = n;
        }
    }
    n = Math.max(1, Math.min(200, n));
    const dummy = 'W'.repeat(n);
    const first = document.querySelector('.zpl-field-row');
    const fs = first && first.querySelector('.zf-font') ? (parseInt(first.querySelector('.zf-font').value, 10) || 24) : 24;
    const fy = first && first.querySelector('.zf-y') ? (parseInt(first.querySelector('.zf-y').value, 10) || 50) : 50;
    const fit = first ? first.dataset.fitLogo === '1' : false;
    let block = zplTextBlock(fit);
    if (first && (first.dataset.box === '1' || !first.dataset.align)) {   /* placed by its X */
        const x = Math.max(0, parseInt(first.querySelector('.zf-x').value, 10) || 0);
        const w = first.dataset.box === '1' ? parseInt(first.querySelector('.zf-w').value, 10) || 0 : 0;
        block = { origin: x, blockW: w > 0 ? w : Math.max(20, cw - x) };
    }
    const charW = fs * 0.6;
    const rows = Math.max(1, Math.ceil((n * charW) / Math.max(1, block.blockW)));
    const needH = rows * fs * 1.05;
    let cls = 'ok';
    let msg = t('eam.inc_zpl_designer.probe_fits', { n: n });
    if (rows >= 2) {
        cls = 'warn';
        msg = t('eam.inc_zpl_designer.probe_wraps', { n: n, rows: rows });
    }
    if (needH > Math.max(1, ch - fy) || block.blockW < charW) {
        cls = 'bad';
        msg = rows >= 2 ? t('eam.inc_zpl_designer.probe_outside_rows', { n: n, rows: rows }) : t('eam.inc_zpl_designer.probe_outside', { n: n });
    }
    st.className = 'zpl-probe-status ' + cls;
    st.textContent = msg;
    canvas.insertAdjacentHTML('beforeend',
        '<div class="zpl-prev-probe" data-cn="<?= WCC_CN ?>" data-css="left:' + block.origin + 'px;top:' + fy + 'px;width:' + block.blockW + 'px;font-size:' + fs + 'px;max-height:' + Math.max(fs, ch - fy) + 'px;">' +
        dummy + '</div>');
}
function zplRotateLogo(delta) {
    const el = document.getElementById('zpl_logo_rotate');
    if (!el) return;
    let deg = ((parseInt(el.value, 10) || 0) + delta) % 360;
    if (deg < 0) deg += 360;
    el.value = deg;
    const lbl = document.getElementById('zpl_logo_rotate_lbl');
    if (lbl) lbl.textContent = deg + '°';
    if (currentLogoImg) {
        const src = currentLogoImg;
        const sw = src.naturalWidth || src.width;
        const sh = src.naturalHeight || src.height;
        const c = document.createElement('canvas');
        const turn = (Math.abs(delta) % 180) === 90;
        c.width = turn ? sh : sw;
        c.height = turn ? sw : sh;
        const ctx = c.getContext('2d');
        ctx.translate(c.width / 2, c.height / 2);
        ctx.rotate(delta * Math.PI / 180);
        ctx.drawImage(src, -sw / 2, -sh / 2);
        const img = new Image();
        img.onload = function () {
            currentLogoImg = img;
            zplReconvertLogo();
        };
        img.src = c.toDataURL('image/png');
        return;
    }
    renderZplPreview();
}

// Bind resize events to render preview
document.getElementById('ls_dpi').addEventListener('change', renderZplPreview);
document.getElementById('ls_label_w').addEventListener('input', renderZplPreview);
document.getElementById('ls_label_h').addEventListener('input', renderZplPreview);

function zplAddField(data = null) {
    const c = document.getElementById('zpl_fields_container');
    const row = document.createElement('div');
    row.className = 'zpl-field-row';
    
    let sel = `<select class="zf-source" aria-label="${escapeHtml(t('eam.inc_zpl_designer.col_source'))}" data-cn="<?= WCC_CN ?>" data-on-change="renderZplPreview()">`;
    ZPL_SOURCES.forEach(s => {
        sel += `<option value="${escapeHtml(s.val)}" ${data && data.source === s.val ? 'selected' : ''}>${escapeHtml(s.label)}</option>`;
    });
    sel += `<option value="__custom" ${data && data.source && data.source.startsWith('custom:') && !ZPL_SOURCES.find(x=>x.val===data.source) ? 'selected' : ''}>${escapeHtml(t('eam.inc_zpl_designer.manual_custom_field'))}</option>`;
    /* stored layout text: escaped before it becomes markup (it was interpolated raw) */
    const tx = k => escapeHtml(t(k));
    const pv = v => escapeHtml(v == null ? '' : String(v));
    sel += `</select>`;

    /* a stored field without an alignment is printed from its X, so it must not come back as "left", which starts at the edge */
    const initAlign = !data ? 'left' : ['left', 'center', 'right'].includes(data.align) ? data.align : '';
    row.innerHTML = `
        <label class="zpl-field-cell zpl-c-text"><span class="zpl-col-lbl">${tx('eam.inc_zpl_designer.col_prefix')}</span><input type="text" class="zf-prefix" placeholder="${tx('eam.inc_zpl_designer.col_prefix')}" value="${data ? pv(data.prefix) : ''}" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></label>
        <div class="zpl-field-cell zpl-c-wide">
            <span class="zpl-col-lbl">${tx('eam.inc_zpl_designer.col_source')}</span>
            ${sel}
            <input type="text" class="zf-custom-src" aria-label="${tx('eam.inc_zpl_designer.manual_custom_field')}" placeholder="custom:FieldKey" data-cn="<?= WCC_CN ?>" data-css="display:none; margin-top:4px;" value="${data && data.source ? pv(data.source) : ''}" data-on-input="renderZplPreview()">
        </div>
        <label class="zpl-field-cell zpl-c-num"><span class="zpl-col-lbl">X</span><input type="number" class="zf-x" placeholder="X" value="${data && data.x != null ? pv(data.x) : '10'}" data-cn="<?= WCC_CN ?>" data-on-input="zplFieldBox(this, true)"></label>
        <label class="zpl-field-cell zpl-c-num"><span class="zpl-col-lbl">Y</span><input type="number" class="zf-y" placeholder="Y" value="${data && data.y != null ? pv(data.y) : '50'}" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></label>
        <label class="zpl-field-cell zpl-c-num"><span class="zpl-col-lbl">${tx('eam.inc_zpl_designer.col_width')}</span><input type="number" class="zf-w" min="0" value="${data && data.w ? pv(data.w) : ''}" data-cn="<?= WCC_CN ?>" data-on-input="zplFieldBox(this, true)"></label>
        <label class="zpl-field-cell zpl-c-num"><span class="zpl-col-lbl">${tx('eam.inc_zpl_designer.col_font')}</span><input type="number" class="zf-font" placeholder="${tx('eam.inc_zpl_designer.col_font')}" value="${data && data.font_size != null ? pv(data.font_size) : '24'}" data-cn="<?= WCC_CN ?>" data-on-input="renderZplPreview()"></label>
        <div class="zpl-field-cell">
            <span class="zpl-col-lbl">${tx('eam.inc_zpl_designer.col_if_too_long')}</span>
            <select class="zf-overflow" aria-label="${tx('eam.inc_zpl_designer.col_if_too_long')}" data-cn="<?= WCC_CN ?>" data-on-change="renderZplPreview()" title="${tx('eam.inc_zpl_designer.overflow_title')}">
                <option value="wrap" ${(data && data.overflow === 'shrink') ? '' : 'selected'}>${tx('eam.inc_zpl_designer.overflow_wrap')}</option>
                <option value="shrink" ${(data && data.overflow === 'shrink') ? 'selected' : ''}>${tx('eam.inc_zpl_designer.overflow_shrink')}</option>
            </select>
        </div>
        <div class="zpl-field-cell">
            <span class="zpl-col-lbl">${tx('eam.inc_zpl_designer.col_align')}</span>
            <div class="zf-justify" role="group" aria-label="${tx('eam.inc_zpl_designer.field_justify')}">
                <button type="button" data-align="left" title="${tx('eam.inc_zpl_designer.left')}" data-cn="<?= WCC_CN ?>" data-on-click="zplJustifyField(this, 'left')">←</button>
                <button type="button" data-align="center" title="${tx('eam.inc_zpl_designer.center')}" data-cn="<?= WCC_CN ?>" data-on-click="zplJustifyField(this, 'center')">C</button>
                <button type="button" data-align="right" title="${tx('eam.inc_zpl_designer.right')}" data-cn="<?= WCC_CN ?>" data-on-click="zplJustifyField(this, 'right')">→</button>
            </div>
        </div>
        <div class="zpl-field-cell">
            <span class="zpl-col-lbl">${tx('eam.inc_zpl_designer.col_logo')}</span>
            <button type="button" class="zf-fit-logo" title="${tx('eam.inc_zpl_designer.fit_logo_title')}" data-cn="<?= WCC_CN ?>" data-on-click="zplToggleFitLogo(this)">🖼</button>
        </div>
        <div class="zpl-field-cell">
            <span class="zpl-col-lbl">${tx('eam.inc_zpl_designer.col_box')}</span>
            <button type="button" class="zf-fit-logo zf-box" title="${tx('eam.inc_zpl_designer.own_box_title')}" aria-label="${tx('eam.inc_zpl_designer.own_box_title')}" data-cn="<?= WCC_CN ?>" data-on-click="zplFieldBox(this)">▭</button>
        </div>
        <div class="zpl-field-cell">
            <span class="zpl-col-lbl">&nbsp;</span>
            <button type="button" class="zpl-remove-btn" title="${tx('eam.inc_zpl_designer.remove_field')}" aria-label="${tx('eam.inc_zpl_designer.remove_field')}" data-cn="<?= WCC_CN ?>" data-on-click="zplRemoveField(this)">X</button>
        </div>
    `;
    row.dataset.align = initAlign;
    row.dataset.box = (!data || data.box) ? '1' : '0';
    row.dataset.fitLogo = (data && (data.fit_logo === true || data.fit_logo === 1 || data.fit_logo === '1')) ? '1' : '0';
    
    const selEl = row.querySelector('.zf-source');
    const custEl = row.querySelector('.zf-custom-src');
    
    const checkCust = () => {
        if(selEl.value === '__custom') {
            custEl.style.display = 'block';
        } else {
            custEl.style.display = 'none';
        }
        renderZplPreview();
    };
    selEl.addEventListener('change', checkCust);
    checkCust();
    
    if (data && data.max_width) row.dataset.maxWidth = data.max_width;
    zplPaintFieldJustify(row);
    c.appendChild(row);
    renderZplPreview();
}

var currentLogoImg = null;   /* js/label-designer.js reads it */

function zplUploadLogo(input) {
    if(!input.files || !input.files[0]) return;
    const file = input.files[0];
    const reader = new FileReader();
    reader.onload = function(e) {
        const img = new Image();
        img.onload = function() {
            currentLogoImg = img;
            zplReconvertLogo();
        };
        img.src = e.target.result;
    };
    reader.readAsDataURL(file);
}

function zplReconvertLogo() {
    if(!currentLogoImg) return;
    
    // Show loader and yield thread so UI updates before heavy processing
    document.getElementById('zpl_logo_preview').innerHTML = `<div class="zpl-loader"></div> <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary)">${escapeHtml(t('eam.inc_zpl_designer.converting'))}</span>`;
    
    setTimeout(() => {
        try {
            const targetWidth = parseInt(document.getElementById('zpl_logo_target_w').value) || 400;
            const scale = targetWidth / currentLogoImg.width;
            const targetHeight = Math.round(currentLogoImg.height * scale);
            
            const canvas = document.createElement('canvas');
            canvas.width = targetWidth;
            canvas.height = targetHeight;
            const ctx = canvas.getContext('2d');
            
            // Fill white background first (for transparent PNGs)
            ctx.fillStyle = '#FFFFFF';
            ctx.fillRect(0, 0, targetWidth, targetHeight);
            ctx.drawImage(currentLogoImg, 0, 0, targetWidth, targetHeight);
            
            const imgData = ctx.getImageData(0, 0, targetWidth, targetHeight);
            const data = imgData.data;
            
            let hexString = '';
            const bytesPerRow = Math.ceil(targetWidth / 8);
            const totalBytes = bytesPerRow * targetHeight;
            
            for (let y = 0; y < targetHeight; y++) {
                for (let x = 0; x < bytesPerRow * 8; x += 8) {
                    let byteVal = 0;
                    for (let b = 0; b < 8; b++) {
                        const px = x + b;
                        if (px < targetWidth) {
                            const idx = (y * targetWidth + px) * 4;
                            const r = data[idx];
                            const g = data[idx+1];
                            const bl = data[idx+2];
                            const a = data[idx+3];
                            
                            // Luminance threshold + alpha
                            const lum = (r * 0.299 + g * 0.587 + bl * 0.114);
                            if (a > 128 && lum < 128) {
                                byteVal |= (1 << (7 - b)); // set bit if black
                            }
                        }
                    }
                    const hex = byteVal.toString(16).toUpperCase().padStart(2, '0');
                    hexString += hex;
                }
                hexString += '\n'; // optional newline for readability
            }
            
            document.getElementById('zpl_logo_hex').value = hexString;
            document.getElementById('zpl_logo_tb').value = totalBytes;
            document.getElementById('zpl_logo_bpr').value = bytesPerRow;
            document.getElementById('zpl_logo_w').value = targetWidth;
            document.getElementById('zpl_logo_h').value = targetHeight;
            document.getElementById('zpl_logo_preview').innerHTML = `<span data-cn="<?= WCC_CN ?>" data-css="color:#10b981">${escapeHtml(t('eam.inc_zpl_designer.image_loaded', { w: targetWidth, h: targetHeight }))}</span>`;
            renderZplPreview();
            
        } catch(err) {
            console.error(err);
            document.getElementById('zpl_logo_preview').innerHTML = `<span data-cn="<?= WCC_CN ?>" data-css="color:#ef4444">${escapeHtml(t('eam.inc_zpl_designer.conversion_error'))}</span>`;
        }
    }, 50); // 50ms delay lets the browser render the spinner
}

/* What is on the screen, as it is saved. The keys of OP-114 (flow, margin, box, w) are written only when they are used. */
function zplLayout() {
    const layout = {
        logo: {
            enabled: document.getElementById('zpl_logo_enabled').checked,
            x: document.getElementById('zpl_logo_x').value,
            y: document.getElementById('zpl_logo_y').value,
            hex: document.getElementById('zpl_logo_hex').value,
            totalBytes: document.getElementById('zpl_logo_tb').value,
            bytesPerRow: document.getElementById('zpl_logo_bpr').value,
            width: document.getElementById('zpl_logo_w').value,
            height: document.getElementById('zpl_logo_h').value,
            reserve: document.getElementById('zpl_logo_reserve') ? document.getElementById('zpl_logo_reserve').checked : false,
            rotate: document.getElementById('zpl_logo_rotate') ? document.getElementById('zpl_logo_rotate').value : '0'
        },
        qr: {
            enabled: document.getElementById('zpl_qr_enabled').checked,
            x: document.getElementById('zpl_qr_x').value,
            y: document.getElementById('zpl_qr_y').value,
            size: document.getElementById('zpl_qr_size').value
        },
        footer: {
            enabled: document.getElementById('zpl_footer_enabled').checked,
            text: document.getElementById('zpl_footer_text').value,
            x: document.getElementById('zpl_footer_x').value,
            y: document.getElementById('zpl_footer_y').value,
            font_size: document.getElementById('zpl_footer_size').value,
            max_width: document.getElementById('zpl_footer_w').value,
            align: document.getElementById('zpl_footer_align').value || 'center'
        },
        fields: []
    };
    
    document.querySelectorAll('.zpl-field-row').forEach(row => {
        let src = row.querySelector('.zf-source').value;
        if(src === '__custom') src = row.querySelector('.zf-custom-src').value;
        
        layout.fields.push({
            prefix: row.querySelector('.zf-prefix').value,
            source: src,
            ...(row.dataset.box === '1' ? { box: true, w: row.querySelector('.zf-w').value } : {}),
            x: row.querySelector('.zf-x').value,
            y: row.querySelector('.zf-y').value,
            font_size: row.querySelector('.zf-font').value,
            align: row.dataset.align || '',
            max_width: row.dataset.maxWidth || '',
            fit_logo: row.dataset.fitLogo === '1',
            overflow: (row.querySelector('.zf-overflow') && row.querySelector('.zf-overflow').value) || 'wrap'
        });
    });
    
    ['logo', 'qr'].forEach(k => {
        if (!document.getElementById('zpl_' + k + '_flow').checked) return;
        layout[k].flow = true;
        layout[k].margin = document.getElementById('zpl_' + k + '_margin').value;
    });
    if (layout.qr.flow) layout.qr.modules = zplCodeModules();   /* the room every label keeps for its code, so all break alike */
    if (document.getElementById('zpl_footer_box').checked) layout.footer.box = true;
    return layout;
}
function gatherZplLayoutJson() {
    return JSON.stringify(zplLayout());
}

function loadZplLayoutJson(jsonStr) {
    function zplParseLayout(raw) {
        if (raw == null || raw === '' || raw === '{}' || raw === '""') return null;
        if (typeof raw === 'object') return raw;
        if (typeof raw !== 'string') return null;
        try {
            let d = JSON.parse(raw);
            if (typeof d === 'string') {
                try { d = JSON.parse(d); } catch (e2) { return null; }
            }
            return (d && typeof d === 'object') ? d : null;
        } catch (e) { return null; }
    }
    const d = zplParseLayout(jsonStr);
    ['logo', 'qr'].forEach(k => {
        const e = (d && d[k]) || {};
        document.getElementById('zpl_' + k + '_flow').checked = !!e.flow;
        document.getElementById('zpl_' + k + '_margin').value = e.flow && e.margin != null ? e.margin : 12;
    });
    document.getElementById('zpl_footer_box').checked = !!(d && d.footer && d.footer.box);
    if (!d || (!d.fields && !d.logo && !d.qr && !d.footer)) {
        const starters = window.WCC_ZPL_DEFAULT_FIELDS;
        if (Array.isArray(starters) && starters.length) {
            document.getElementById('zpl_fields_container').innerHTML = '';
            starters.forEach(f => zplAddField(Object.assign({ align: 'left', box: true }, f)));
        } else if (!document.querySelector('.zpl-field-row')) {
            zplAddField({prefix: t('eam.inc_zpl_designer.prefix_model') + ' ', source: 'equip_name', x: 10, y: 100, font_size: 24, align: 'left', box: true});
            zplAddField({prefix: t('eam.inc_zpl_designer.prefix_serial') + ' ', source: 'oem_serial', x: 10, y: 140, font_size: 24, align: 'left', box: true});
        }
        zplPlaceNewCode();
        renderZplPreview();
        return;
    }
    try {
        if(d.logo) {
            document.getElementById('zpl_logo_enabled').checked = d.logo.enabled;
            document.getElementById('zpl_logo_x').value = d.logo.x;
            document.getElementById('zpl_logo_y').value = d.logo.y;
            document.getElementById('zpl_logo_hex').value = d.logo.hex || '';
            document.getElementById('zpl_logo_tb').value = d.logo.totalBytes || '';
            document.getElementById('zpl_logo_bpr').value = d.logo.bytesPerRow || '';
            document.getElementById('zpl_logo_w').value = d.logo.width || 100;
            document.getElementById('zpl_logo_h').value = d.logo.height || 50;
            if (d.logo.hex && d.logo.width) document.getElementById('zpl_logo_target_w').value = d.logo.width;
            zplLogoFromHex(d.logo);
            if (document.getElementById('zpl_logo_reserve')) {
                document.getElementById('zpl_logo_reserve').checked = !!d.logo.reserve;
            }
            if (document.getElementById('zpl_logo_rotate')) {
                document.getElementById('zpl_logo_rotate').value = d.logo.rotate || 0;
                const lbl = document.getElementById('zpl_logo_rotate_lbl');
                if (lbl) lbl.textContent = (parseInt(d.logo.rotate, 10) || 0) + '°';
            }
            if(d.logo.hex) document.getElementById('zpl_logo_preview').innerHTML = `<span data-cn="<?= WCC_CN ?>" data-css="color:#10b981">${escapeHtml(t('eam.inc_zpl_designer.existing_logo'))}</span>`;
        }
        if(d.qr) {
            document.getElementById('zpl_qr_enabled').checked = d.qr.enabled;
            document.getElementById('zpl_qr_x').value = d.qr.x;
            document.getElementById('zpl_qr_y').value = d.qr.y;
            document.getElementById('zpl_qr_size').value = d.qr.size;
        }
        if(d.footer) {
            document.getElementById('zpl_footer_enabled').checked = d.footer.enabled;
            document.getElementById('zpl_footer_text').value = d.footer.text;
            document.getElementById('zpl_footer_x').value = d.footer.x;
            document.getElementById('zpl_footer_y').value = d.footer.y;
            document.getElementById('zpl_footer_size').value = d.footer.font_size;
            document.getElementById('zpl_footer_w').value = d.footer.max_width;
            if (d.footer.align) document.getElementById('zpl_footer_align').value = d.footer.align;
        }
        document.getElementById('zpl_fields_container').innerHTML = '';
        if(d.fields) {
            d.fields.forEach(f => zplAddField(f));
        }
        renderZplPreview();
        zplSyncJustifyButtons();
    } catch(e) {
        console.error("ZPL Load Error", e);
    }
}
</script>
