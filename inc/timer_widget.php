<?php


require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/csrf.php';  /* the lock form's token */
/**
 * CMMS session lifespan widget — same chrome timer.js drives on the hub.
 * Minutes come from login: app_settings session_lockout_time, or a shorter
 * personal override when RBAC allows it. Do not hardcode a duration here.
 *
 * Usage:
 *   $wcc_timer_mode = 'sidebar';  // inside nav.php (collapsed gauge + expanded blocks)
 *   $wcc_timer_mode = 'strip';    // inline (e.g. inside an existing footer)
 *   $wcc_timer_mode = 'footer';   // fixed slim bar at the bottom of the viewport
 */
$wcc_timer_mode = $wcc_timer_mode ?? 'strip';
$wcc_timer_include_js = $wcc_timer_include_js ?? true;

$wcc_timer_inner = static function (): void { ?>
  <svg class="mini-gauge-svg" id="miniGaugeSvg" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2" aria-hidden="true">
    <path d="M4 15a9 9 0 1 1 16 0" stroke="rgba(148,163,184,0.35)"/>
    <path id="miniGaugeValue" d="M4 15a9 9 0 0 1 9-9" stroke="#10b981" data-cn="<?= WCC_CN ?>" data-css="transition: stroke 0.3s;"/>
    <circle id="miniGaugeDot" cx="13" cy="13" r="2" fill="#10b981" stroke="none" data-cn="<?= WCC_CN ?>" data-css="transition: fill 0.3s;"/>
    <path id="miniGaugeNeedle" d="M13 13l4 -4" stroke="#10b981" data-cn="<?= WCC_CN ?>" data-css="transition: stroke 0.3s;"/>
  </svg>
  <div class="wcc-timer-track">
    <div id="timerLabel">//SYS.LIFESPAN//</div>
    <div id="blockContainer"></div>
  </div>
<?php };
?>
<?php if ($wcc_timer_mode === 'sidebar'): ?>
<div class="collapsed-widget wcc-lock-trigger" title="<?= __e('inc.timer_widget.lock_hint') ?>" role="button" tabindex="0" aria-label="<?= __e('inc.timer_widget.lock_hint') ?>" data-cn="<?= WCC_CN ?>" data-on-click="wccLockWorkstation()" data-on-keydown="wccLockKey(event)">
  <svg class="mini-gauge-svg" id="miniGaugeSvg" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2" aria-hidden="true">
    <path d="M4 15a9 9 0 1 1 16 0" stroke="rgba(255,255,255,0.1)"/>
    <path id="miniGaugeValue" d="M4 15a9 9 0 0 1 9-9" stroke="#10b981" data-cn="<?= WCC_CN ?>" data-css="transition: stroke 0.3s;"/>
    <circle id="miniGaugeDot" cx="13" cy="13" r="2" fill="#10b981" stroke="none" data-cn="<?= WCC_CN ?>" data-css="transition: fill 0.3s;"/>
    <path id="miniGaugeNeedle" d="M13 13l4 -4" stroke="#10b981" data-cn="<?= WCC_CN ?>" data-css="transition: stroke 0.3s;"/>
  </svg>
</div>
<div class="expanded-widget wcc-lock-trigger" id="industrialTimer" title="<?= __e('inc.timer_widget.lock_hint') ?>" role="button" tabindex="0" aria-label="<?= __e('inc.timer_widget.lock_hint') ?>" data-cn="<?= WCC_CN ?>" data-on-click="wccLockWorkstation()" data-on-keydown="wccLockKey(event)">
  <div id="timerLabel">//SYS.LIFESPAN//</div>
  <div id="blockContainer"></div>
</div>
<?php else: ?>
<style nonce="<?= WCC_CN ?>">
  .wcc-timer-strip,.wcc-timer-dock .wcc-timer-inner{
    display:flex;align-items:center;gap:10px;min-width:0;width:100%;max-width:min(640px,100%)}
  .wcc-timer-strip{min-height:32px;padding:4px 8px;border-radius:8px}
  .wcc-timer-strip .mini-gauge-svg,
  .wcc-timer-dock .mini-gauge-svg{width:22px;height:22px;flex-shrink:0;filter:drop-shadow(0 0 4px rgba(16,185,129,.35))}
  .wcc-timer-strip .mini-gauge-svg path,
  .wcc-timer-dock .mini-gauge-svg path{stroke-linecap:round;stroke-linejoin:round}
  .wcc-timer-track{flex:1;min-width:0}
  .wcc-timer-strip #timerLabel,
  .wcc-timer-dock #timerLabel{color:#94a3b8;font-size:.58rem;font-weight:800;letter-spacing:.12em;
    text-transform:uppercase;margin:0 0 3px;line-height:1}
  .wcc-timer-strip #blockContainer,
  .wcc-timer-dock #blockContainer{display:flex;gap:2px;width:100%;flex-wrap:nowrap}
  .wcc-timer-strip .time-block,
  .wcc-timer-dock .time-block{flex:1;min-width:3px;height:8px;border-radius:2px;background:transparent;
    transition:background .3s ease,box-shadow .3s ease}
  .wcc-timer-dock{
    position:fixed;left:0;right:0;bottom:0;z-index:80;
    display:flex;align-items:center;justify-content:center;
    min-height:34px;
    padding:5px 14px calc(5px + env(safe-area-inset-bottom,0px));
    border-top:1px solid rgba(148,163,184,.22);
    background:rgba(2,6,23,.94);
    backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px)}
  html.theme-light .wcc-timer-dock,
  html.light-theme .wcc-timer-dock,
  html[data-theme="light"] .wcc-timer-dock{
    background:rgba(248,250,252,.96);border-top-color:#e2e8f0}
  html.theme-light .wcc-timer-strip #timerLabel,
  html.theme-light .wcc-timer-dock #timerLabel,
  html.light-theme .wcc-timer-strip #timerLabel,
  html.light-theme .wcc-timer-dock #timerLabel,
  html[data-theme="light"] .wcc-timer-strip #timerLabel,
  html[data-theme="light"] .wcc-timer-dock #timerLabel{color:#64748b}
  @media print{
    .wcc-timer-dock,.wcc-timer-strip{display:none!important}
  }
</style>
<?php if ($wcc_timer_mode === 'footer'): ?>
<div class="wcc-timer-dock no-print wcc-lock-trigger" title="<?= __e('inc.timer_widget.lock_hint') ?>" role="button" tabindex="0" aria-label="<?= __e('inc.timer_widget.lock_hint') ?>" data-cn="<?= WCC_CN ?>" data-on-click="wccLockWorkstation()" data-on-keydown="wccLockKey(event)">
  <div class="wcc-timer-inner">
    <?php $wcc_timer_inner(); ?>
  </div>
</div>
<?php else: ?>
<div class="wcc-timer-strip wcc-lock-trigger" title="<?= __e('inc.timer_widget.lock_hint') ?>" role="button" tabindex="0" aria-label="<?= __e('inc.timer_widget.lock_hint') ?>" data-cn="<?= WCC_CN ?>" data-on-click="wccLockWorkstation()" data-on-keydown="wccLockKey(event)">
  <?php $wcc_timer_inner(); ?>
</div>
<?php endif; ?>
<?php endif; ?>
<?php if (empty($GLOBALS['wcc_lock_form_done'])): $GLOBALS['wcc_lock_form_done'] = true; ?>
<?php /* Lock this workstation (lock.php, F027): a POST with the page's CSRF token - the fork used a plain GET
         link, so any page could lock anybody's screen. The session stays; only the same password unlocks. */ ?>
<form id="wccLockForm" method="post" action="/lock.php" hidden>
  <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
  <input type="hidden" name="action" value="lock">
  <input type="hidden" name="return" value="">
</form>
<style nonce="<?= WCC_CN ?>">.wcc-lock-trigger{cursor:pointer}.wcc-lock-trigger:focus-visible{outline:2px solid #10b981;outline-offset:2px;border-radius:6px}</style>
<script nonce="<?= WCC_CN ?>">
function wccLockWorkstation() {
    var f = document.getElementById('wccLockForm');
    if (!f) { return; }
    f.elements['return'].value = location.pathname + location.search;
    var msg = (typeof t === 'function') ? t('inc.timer_widget.lock_confirm') : 'Lock this workstation? Your session stays open; only your password unlocks it.';
    var btn = (typeof t === 'function') ? t('inc.timer_widget.lock_button') : 'Lock';
    if (typeof wccConfirmSubmit === 'function') { wccConfirmSubmit(f, msg, btn); } else { f.submit(); }
}
function wccLockKey(e) {
    if (e && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); wccLockWorkstation(); }
}
</script>
<?php endif; ?>
<?php if ($wcc_timer_include_js): ?>
<script src="/timer.js?v=<?= (int)(@filemtime(dirname(__DIR__) . '/timer.js') ?: time()) ?>"></script>
<?php endif; ?>
