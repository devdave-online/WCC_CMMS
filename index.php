<?php

require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/inc/i18n.php';  /* __js() in the dial below - loaded here, not assumed */
// WCC Hub — Radial Module Selector
// Authenticated Hub. User must log in first.
/* First run: the hub has nothing to show a database that has not been set up, and auth.php would
   bounce the visitor to a login page that cannot work. app_settings.installed decides. */
require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/install.php';
if (!wcc_install_completed(get_wcc_db_connection())) {
    header('Location: /install/');
    exit;
}

require_once __DIR__ . '/auth.php';
$HUB_ALLOWED = [
    'ppr'  => can('ppr.view'),
    'cmms' => true,
    'ppcl' => can('ppcl.view'),
    'pcm'  => can('pcm.view'),   /* People & Competence - DTMS reworked, 2026-10-01 */
];
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= wcc_locale_dir() ?>">
<head>
<?= wcc_csp_script_tag() ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#0c1525">
<title><?= __e('app.name') ?></title>
<link href="/fonts/inter/inter.css" rel="stylesheet">
<style nonce="<?= WCC_CN ?>">
/* ═══════════ Theme tokens ═══════════ */
:root {
  --font: 'Inter', system-ui, -apple-system, sans-serif;

  /* DARK PREMIUM THEME */
  --bg-1: #030712;
  --bg-2: #0f172a;
  --surface: rgba(15, 23, 42, 0.6);
  --surface-border: rgba(255, 255, 255, 0.08);
  --text-1: #f8fafc;
  --text-2: #94a3b8;
  --text-3: #475569;
  
  /* Knob Tokens */
  --cap-top: rgba(30, 41, 59, 0.6);
  --cap-bot: rgba(2, 6, 23, 0.8);
  
  /* Card Tokens */
  --card-bg: rgba(255, 255, 255, 0.02);
  --card-border: rgba(255, 255, 255, 0.04);
  --card-hover-bg: rgba(255, 255, 255, 0.05);
  
  --shadow-card: 0 10px 40px -10px rgba(0,0,0,0.6);
  
  /* State */
  --accent-h: 220;
}

/* Light theme overrides - Clean and airy glass */
html[data-theme="light"] {
  --bg-1: #f8fafc;
  --bg-2: #e2e8f0;
  --surface: rgba(255, 255, 255, 0.7);
  --surface-border: rgba(0, 0, 0, 0.08);
  --text-1: #0f172a;
  --text-2: #475569;
  --text-3: #94a3b8;
  --cap-top: rgba(255, 255, 255, 0.8);
  --cap-bot: rgba(226, 232, 240, 0.9);
  --card-bg: rgba(255, 255, 255, 0.5);
  --card-border: rgba(255, 255, 255, 0.8);
  --card-hover-bg: rgba(255, 255, 255, 0.9);
  --shadow-card: 0 10px 30px -10px rgba(0,0,0,0.1);
}

/* Accent computed dynamically via inline styles on JS update */
:root, html[data-theme="light"] {
  --accent:       hsl(var(--accent-h) 85% 60%);
  --accent-dark:  hsl(var(--accent-h) 90% 50%);
  --accent-glow:  hsl(var(--accent-h) 90% 60% / 0.5);
  --accent-faint: hsl(var(--accent-h) 70% 50% / 0.15);
}

/* ═══════════ Reset & Base ═══════════ */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html, body { width: 100%; min-height: 100vh; min-height: 100dvh; }
body {
  font-family: var(--font);
  background-color: var(--bg-1);
  background-image: 
    radial-gradient(circle at 15% 50%, rgba(255,255,255,0.03), transparent 25%),
    radial-gradient(circle at 85% 30%, rgba(255,255,255,0.03), transparent 25%),
    radial-gradient(circle at 50% -10%, var(--accent-faint), transparent 50%);
  color: var(--text-1);
  display: flex;
  flex-direction: column;
  align-items: stretch;
  overflow-x: hidden;
  transition: background 0.6s cubic-bezier(0.22, 1, 0.36, 1), color 0.3s ease;
}

/* ═══════════ Hub layout ═══════════ */
.hub {
  width: 100%;
  max-width: 1000px;
  margin: 0 auto;
  padding: 30px 24px 24px;
  display: flex;
  flex-direction: column;
  align-items: center;
  position: relative;
  z-index: 1;
  flex: 1 1 auto;
}

.hub-footer {
  width: 100%;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 12px;
  min-height: 40px;
  padding: 8px 16px calc(8px + env(safe-area-inset-bottom, 0px));
  border-top: 1px solid var(--surface-border);
  background: var(--surface);
  backdrop-filter: blur(16px);
  -webkit-backdrop-filter: blur(16px);
  z-index: 20;
}
.hub-footer .wcc-timer-strip {
  max-width: min(640px, 100%);
}

/* ═══════════ Header ═══════════ */
.hub-header {
  width: 100%;
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 0 0 20px;
}
.hub-header h1 {
  font-size: clamp(1.4rem, 3vw, 1.8rem);
  font-weight: 900;
  letter-spacing: -0.03em;
  background: linear-gradient(135deg, var(--text-1) 20%, var(--text-3));
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  text-shadow: 0 4px 20px rgba(0,0,0,0.1);
}

.theme-btn {
  width: 48px; height: 48px;
  border: 1px solid var(--surface-border);
  border-radius: 16px;
  background: var(--surface);
  backdrop-filter: blur(12px);
  -webkit-backdrop-filter: blur(12px);
  color: var(--text-2);
  font-size: 1.3rem;
  cursor: pointer;
  display: grid;
  place-items: center;
  box-shadow: 0 4px 15px rgba(0,0,0,0.2), inset 0 1px 1px rgba(255,255,255,0.1);
  transition: all 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
}
.theme-btn:hover { 
  background: var(--card-hover-bg); 
  transform: translateY(-3px) scale(1.05);
  border-color: rgba(255,255,255,0.2);
  color: var(--text-1);
  box-shadow: 0 8px 25px rgba(0,0,0,0.3), inset 0 1px 1px rgba(255,255,255,0.2);
}

/* ═══════════ Selector area ═══════════ */
.selector-area {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 20px;
  padding: 30px 0 0;
  position: relative;
}

/* ═══════════ THE RADIAL KNOB (Ultra-Premium Orbs) ═══════════ */
.knob-wrap {
  --radius: clamp(130px, 28vw, 180px); /* Reduced size by ~15% */
  width: var(--radius);
  aspect-ratio: 1;
  position: relative;
  user-select: none;
  -webkit-user-select: none;
  border-radius: 50%;
  margin: 60px 0; /* Increased margin to prevent icons from overflowing text */
}

/* Ambient Outer Glow */
.knob-wrap::before {
  content: '';
  position: absolute;
  inset: -40%;
  border-radius: 50%;
  background: radial-gradient(circle at 50% 50%, var(--accent-faint) 0%, transparent 60%);
  opacity: 0.3;
  transition: opacity 0.6s ease;
  pointer-events: none;
  z-index: 0;
}
.knob-wrap.open::before {
  opacity: 1;
}

/* Central Machined Glass Cap */
.knob-cap {
  position: absolute;
  inset: 0;
  border-radius: 50%;
  background: var(--cap-top);
  backdrop-filter: blur(20px);
  -webkit-backdrop-filter: blur(20px);
  border: 1px solid rgba(255,255,255,0.15);
  box-shadow: 
    inset 0 4px 15px rgba(255,255,255,0.1),
    inset 0 -4px 15px rgba(0,0,0,0.5),
    0 15px 40px rgba(0,0,0,0.7),
    0 0 0 1px rgba(0,0,0,0.5);
  z-index: 10;
  cursor: pointer;
  transition: all 0.4s cubic-bezier(0.34, 1.56, 0.64, 1);
  display: flex;
  align-items: center;
  justify-content: center;
}
.knob-cap:hover { 
  transform: scale(1.04); 
  border-color: rgba(255,255,255,0.3);
  box-shadow: 
    inset 0 4px 20px rgba(255,255,255,0.2),
    inset 0 -4px 15px rgba(0,0,0,0.6),
    0 20px 50px rgba(0,0,0,0.8),
    0 0 30px var(--accent-faint);
}
.knob-cap:active { transform: scale(0.96); }

/* Nested icon inside cap */
.cap-icon {
  font-size: 3rem;
  opacity: 0;
  transform: scale(0.5);
  transition: all 0.4s cubic-bezier(0.34, 1.56, 0.64, 1);
  pointer-events: none;
  filter: drop-shadow(0 0 20px var(--accent-glow)) drop-shadow(0 4px 8px rgba(0,0,0,0.5));
}
.knob-wrap:not(.open) .cap-icon.has-icon {
  opacity: 1;
  transform: scale(1);
}

/* Glowing Indicator Needle */
.knob-pointer {
  position: absolute;
  inset: 0;
  border-radius: 50%;
  z-index: 11;
  pointer-events: none;
  --knob-angle: 0deg; /* Default angle */
  transform: rotate(var(--knob-angle));
  transition: transform 0.6s cubic-bezier(0.34, 1.56, 0.64, 1);
}
.knob-pointer::after {
  content: '';
  position: absolute;
  width: 6px; height: 18%;
  left: 50%; top: 12%;
  transform: translateX(-50%);
  border-radius: 10px;
  background: var(--accent);
  box-shadow: 
    0 0 12px var(--accent-glow),
    0 0 25px var(--accent-glow),
    inset 0 2px 4px rgba(255,255,255,0.8);
  transition: background 0.4s ease, box-shadow 0.4s ease;
}

/* ═══════════ Orbiting Quadrants (Glass Orbs) ═══════════ */
.mod-items {
  list-style: none;
  position: absolute;
  inset: 0;
  z-index: 5; /* Sit behind the cap so they emerge outward */
  pointer-events: none;
}

.mod-items li {
  position: absolute;
  width: 70px; /* slightly smaller orbs */
  height: 70px;
  left: calc(50% - 35px);
  top: calc(50% - 35px);
  border-radius: 50%;
  background: rgba(15, 23, 42, 0.85);
  backdrop-filter: blur(16px);
  -webkit-backdrop-filter: blur(16px);
  border: 1px solid rgba(255,255,255,0.12);
  box-shadow: 0 8px 25px rgba(0,0,0,0.6);
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  opacity: 0;
  pointer-events: auto;
  cursor: pointer;
  transition: all 0.6s cubic-bezier(0.34, 1.56, 0.64, 1);
  /* Orbital math */
  --orbit: 0px;
  --angle: 0deg;
  transform: rotate(var(--angle)) translateY(var(--orbit)) rotate(calc(var(--angle) * -1)) scale(0.4);
}

/* Light mode orb overrides */
html[data-theme="light"] .mod-items li {
  background: rgba(255, 255, 255, 0.9);
  box-shadow: 0 8px 25px rgba(0,0,0,0.15);
}

.knob-wrap:not(.open) .mod-items li {
  pointer-events: none;
}

/* Expanded state: move outwards and scale up */
.knob-wrap.open .mod-items li {
  --orbit: calc(var(--radius) * -0.75); /* Tighter orbit, small gap from knob */
  opacity: 1;
  transform: rotate(var(--angle)) translateY(var(--orbit)) rotate(calc(var(--angle) * -1)) scale(1);
}

/* Assign angles */
.mod-items li:nth-child(1) { --angle: 0deg; }
.mod-items li:nth-child(2) { --angle: 90deg; }
.mod-items li:nth-child(3) { --angle: 180deg; }
.mod-items li:nth-child(4) { --angle: 270deg; }

/* Staggered emergence */
.knob-wrap.open .mod-items li:nth-child(1) { transition-delay: 0.04s; }
.knob-wrap.open .mod-items li:nth-child(2) { transition-delay: 0.08s; }
.knob-wrap.open .mod-items li:nth-child(3) { transition-delay: 0.12s; }
.knob-wrap.open .mod-items li:nth-child(4) { transition-delay: 0.16s; }

/* Module emoji inside orbs */
.mod-items li .mod-ico {
  font-size: 2rem;
  line-height: 1;
  filter: drop-shadow(0 4px 8px rgba(0,0,0,0.4));
  transition: all 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
}

.mod-items li .mod-tag {
  font-size: 0.6rem;
  font-weight: 800;
  letter-spacing: 0.1em;
  color: var(--text-2);
  margin-top: 6px;
  text-transform: uppercase;
  transition: color 0.3s ease;
}

/* Hover effects on the orbs */
.mod-items li:hover {
  background: rgba(30, 41, 59, 0.95);
  border-color: rgba(255,255,255,0.4);
  box-shadow: 0 15px 40px rgba(0,0,0,0.7), 0 0 25px var(--accent-faint);
  /* Lift it slightly further out on hover */
  transform: rotate(var(--angle)) translateY(calc(var(--orbit) - 8px)) rotate(calc(var(--angle) * -1)) scale(1.15);
  z-index: 6;
}
html[data-theme="light"] .mod-items li:hover {
  background: #fff;
}
.mod-items li:hover .mod-ico {
  filter: drop-shadow(0 0 20px var(--accent-glow)) drop-shadow(0 4px 8px rgba(0,0,0,0.4));
}
.mod-items li:hover .mod-tag {
  color: var(--text-1);
}

/* Selected item state */
.mod-items li.selected {
  border-color: var(--accent);
  box-shadow: 0 0 25px var(--accent-glow), inset 0 0 15px var(--accent-faint);
}
.mod-items li.selected .mod-ico {
  filter: drop-shadow(0 0 25px var(--accent-glow)) drop-shadow(0 4px 8px rgba(0,0,0,0.5));
  transform: scale(1.1);
}
.mod-items li.selected .mod-tag { color: var(--accent); }

/* Hidden radio */
.mod-items input[type="radio"] {
  appearance: none;
  position: absolute;
  inset: 0;
  cursor: pointer;
  z-index: -1;
}

/* ═══════════ Module label below knob ═══════════ */
.module-label {
  text-align: center;
  min-height: 85px;
  transition: opacity 0.3s ease, transform 0.3s ease;
  display: flex;
  flex-direction: column;
  align-items: center;
}
.module-label h2 {
  font-size: clamp(1.6rem, 5vw, 2.4rem);
  font-weight: 900;
  letter-spacing: -0.03em;
  color: var(--text-1);
  text-shadow: 0 0 35px var(--accent-glow);
  transition: color 0.4s ease, text-shadow 0.4s ease;
}
.module-label p {
  color: var(--text-2);
  font-size: 1.05rem;
  font-weight: 500;
  margin-top: 8px;
  letter-spacing: 0.02em;
}
.module-label.idle h2 {
  color: var(--text-3);
  text-shadow: none;
}

/* Lock indicator */
.lock-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-top: 16px;
  padding: 6px 16px;
  border-radius: 100px;
  background: var(--surface);
  border: 1px solid rgba(255,255,255,0.08);
  box-shadow: 0 6px 20px rgba(0,0,0,0.3);
  color: var(--accent);
  font-size: 0.75rem;
  font-weight: 800;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  opacity: 0;
  transform: translateY(10px);
  transition: all 0.4s cubic-bezier(0.34, 1.56, 0.64, 1);
  cursor: pointer;
  backdrop-filter: blur(12px);
  -webkit-backdrop-filter: blur(12px);
}
.lock-badge.show { opacity: 1; transform: translateY(0); }
.lock-badge:hover { 
  background: var(--accent); 
  color: #fff; 
  box-shadow: 0 8px 25px var(--accent-glow);
  transform: translateY(-2px);
}

/* ═══════════ Action Area (Enter Button) ═══════════ */
.action-area {
  margin-top: 40px;
  display: flex;
  justify-content: center;
  align-items: center;
  width: 100%;
  opacity: 0;
  pointer-events: none;
  transform: translateY(20px);
  transition: all 0.5s cubic-bezier(0.34, 1.56, 0.64, 1);
}
.action-area.visible {
  opacity: 1;
  pointer-events: auto;
  transform: translateY(0);
}
.action-area .btn-enter {
  font-size: 1.25rem;
  padding: 16px 48px;
  border-radius: 24px;
  box-shadow: 0 15px 40px rgba(0,0,0,0.5), inset 0 1px 1px rgba(255,255,255,0.2);
  background: linear-gradient(135deg, var(--accent), var(--accent-dark));
  color: #fff;
  font-weight: 800;
  letter-spacing: 0.02em;
  display: flex;
  align-items: center;
  gap: 12px;
  border: 1px solid rgba(255,255,255,0.1);
  transition: all 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
  cursor: pointer;
}
.action-area .btn-enter:hover {
  transform: translateY(-4px) scale(1.02);
  box-shadow: 0 20px 50px rgba(0,0,0,0.7), 0 0 30px var(--accent-glow);
  border-color: rgba(255,255,255,0.3);
}
.action-area .btn-enter:active {
  transform: translateY(0) scale(0.98);
}
.action-area .btn-enter span {
  font-size: 1.5rem;
  transition: transform 0.3s ease;
}
.action-area .btn-enter:hover span {
  transform: translateX(6px);
}

/* ═══════════ Prompt text ═══════════ */
.prompt {
  text-align: center;
  padding: 40px 20px;
  color: var(--text-3);
  font-size: 1.1rem;
  font-weight: 600;
  opacity: 0.8;
}
.prompt .hint {
  display: block;
  margin-top: 10px;
  font-size: 0.9rem;
  font-weight: 400;
  color: var(--text-2);
}

/* ═══════════ Modal (Premium Edition) ═══════════ */
.modal-overlay {
  position: fixed; inset: 0;
  background: rgba(0, 0, 0, 0.7);
  backdrop-filter: blur(16px);
  -webkit-backdrop-filter: blur(16px);
  z-index: 1000;
  display: flex; align-items: center; justify-content: center;
  opacity: 0; pointer-events: none;
  transition: opacity 0.4s ease;
}
.modal-overlay.active { opacity: 1; pointer-events: all; }
.modal-content {
  background: rgba(15, 23, 42, 0.85);
  border: 1px solid rgba(255,255,255,0.1);
  border-radius: 28px;
  padding: 40px;
  width: 90%; max-width: 440px;
  transform: translateY(30px) scale(0.9);
  transition: transform 0.4s cubic-bezier(0.34, 1.56, 0.64, 1);
  box-shadow: 0 25px 60px -12px rgba(0,0,0,0.9), inset 0 1px 1px rgba(255,255,255,0.1);
  text-align: center;
}
html[data-theme="light"] .modal-content {
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 25px 60px -12px rgba(0,0,0,0.3);
}
.modal-overlay.active .modal-content { transform: translateY(0) scale(1); }
.modal-content h3 { 
  margin-bottom: 16px; 
  font-size: 1.7rem; 
  color: var(--text-1); 
  font-weight: 900; 
  letter-spacing: -0.02em; 
}
.modal-content p { 
  color: var(--text-2); 
  font-size: 1.05rem; 
  margin-bottom: 32px; 
  line-height: 1.6; 
}

.btn {
  padding: 14px 24px; 
  border-radius: 16px; 
  font-weight: 700; 
  border: none; 
  cursor: pointer; 
  transition: all 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
  flex: 1; 
  color: #fff; 
  font-size: 1rem; 
  display: inline-flex; 
  justify-content: center; 
  align-items: center;
}
.btn:hover { transform: translateY(-3px); box-shadow: 0 8px 25px rgba(0,0,0,0.4); }
.btn:active { transform: translateY(-1px); }
.btn-rose { 
  background: linear-gradient(135deg, #f43f5e, #be123c); 
  box-shadow: 0 4px 15px rgba(225, 29, 72, 0.4);
}
.btn-rose:hover { box-shadow: 0 8px 30px rgba(225, 29, 72, 0.6); }

.btn-blue { 
  background: var(--surface);
  border: 1px solid var(--surface-border);
  color: var(--text-1);
}
.btn-blue:hover {
  background: var(--surface-border);
}

/* ═══════════ Responsive ═══════════ */
@media (max-width: 600px) {
  .hub { padding: 20px 16px 60px; }
  .cards-grid { grid-template-columns: 1fr; gap: 16px; }
  .mod-card { padding: 28px 20px; }
}
@media (prefers-reduced-motion: reduce) {
  *, *::before, *::after { transition-duration: 0.01ms !important; animation-duration: 0.01ms !important; }
}
</style>
</head>
<body>

<div class="hub">
  <!-- Header -->
  <header class="hub-header">
    <h1><?= __e('app.name') ?></h1>
    <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px;">
      <button class="theme-btn" id="themeToggle" title="<?= __e('hub.dial.toggle_theme') ?>" aria-label="<?= __e('hub.dial.toggle_light_dark_theme') ?>">🌙</button>
      <a href="/login.php?logout=1" class="theme-btn" data-cn="<?= WCC_CN ?>" data-css="text-decoration:none; display:flex; align-items:center; justify-content:center; color: #f43f5e; font-size:1.1rem;" title="<?= __e('nav.logout') ?>" aria-label="<?= __e('nav.logout') ?>">🚪</a>
    </div>
  </header>

  <!-- Radial Selector -->
  <div class="selector-area">
    <div class="knob-wrap" id="knobWrap">
      <div class="knob-ring"></div>

      <ul class="mod-items">
        <li data-module="ppr" data-hue="170">
          <span class="mod-ico">🏭</span>
          <span class="mod-tag">PPR</span>
          <input type="radio" name="module" value="ppr" aria-label="<?= __e('a11y.module_choice', ['name' => 'PPR']) ?>" />
        </li>
        <li data-module="cmms" data-hue="225">
          <span class="mod-ico">🔧</span>
          <span class="mod-tag">CMMS</span>
          <input type="radio" name="module" value="cmms" aria-label="<?= __e('a11y.module_choice', ['name' => 'CMMS']) ?>" />
        </li>
        <li data-module="ppcl" data-hue="155">
          <span class="mod-ico">🔬</span>
          <span class="mod-tag">PPCL</span>
          <input type="radio" name="module" value="ppcl" aria-label="<?= __e('a11y.module_choice', ['name' => 'PPCL']) ?>" />
        </li>
        <li data-module="pcm" data-hue="0">
          <span class="mod-ico">🎓</span>
          <span class="mod-tag">PCM</span>
          <input type="radio" name="module" value="pcm" aria-label="<?= __e('a11y.module_choice', ['name' => 'PCM']) ?>" />
        </li>
      </ul>

      <div class="knob-cap" id="knobCap">
        <div class="cap-icon" id="capIcon"></div>
      </div>
      <div class="knob-pointer" id="knobPointer"></div>
    </div>

    <div class="module-label idle" id="moduleLabel">
      <h2 id="moduleName"><?= __e('hub.dial.tap_the_knob') ?></h2>
      <p id="moduleDesc"><?= __e('hub.dial.select_module') ?></p>
      <div class="lock-badge" id="lockBadge" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('unlockModal').classList.add('active')">🔒 <?= __e('hub.dial.locked_to_device') ?></div>
    </div>
  </div>

  <!-- Module content -->
  <div class="prompt" id="prompt">
    <?= __e('hub.dial.prompt') ?>
    <span class="hint"><?= __e('hub.dial.prompt_hint') ?></span>
  </div>
  <div class="action-area" id="actionArea">
    <button class="btn-enter" id="enterBtn" data-cn="<?= WCC_CN ?>" data-on-click="enterCurrentModule()">
      <?= __e('hub.dial.enter_workspace') ?> <span>→</span>
    </button>
  </div>
</div>

<footer class="hub-footer no-print" role="status" aria-label="<?= __e('inc.timer_widget.session_lifespan') ?>">
  <?php
    $wcc_timer_mode = 'strip';
    $wcc_timer_include_js = true;
    require __DIR__ . '/inc/timer_widget.php';
  ?>
</footer>

<!-- Unlock Modal -->
<div class="modal-overlay" id="unlockModal">
  <div class="modal-content">
    <h3><?= __e('hub.dial.unlock_module') ?></h3>
    <p><?= __e('hub.dial.unlock_confirm') ?></p>
    <div data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 10px;">
      <button class="btn btn-rose" data-cn="<?= WCC_CN ?>" data-on-click="unlockModule()"><?= __e('hub.dial.yes_unlock') ?></button>
      <button class="btn btn-blue" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('unlockModal').classList.remove('active')"><?= __e('btn.cancel') ?></button>
    </div>
  </div>
</div>

<script nonce="<?= WCC_CN ?>">
/* ═══════════ Module definitions ═══════════ */
const HUB_ALLOWED = <?= json_encode($HUB_ALLOWED, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const MODULES = {
  ppr: {
    name: <?= __js('hub.dial.ppr_name') ?>,
    desc: <?= __js('hub.dial.ppr_desc') ?>,
    hue: 170,
    path: '_ppr/index.php'
  },
  cmms: {
    name: <?= __js('hub.dial.cmms_name') ?>,
    desc: <?= __js('hub.dial.cmms_desc') ?>,
    hue: 225,
    path: <?= json_encode(ltrim(wcc_landing_page(null, true), '/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>   /* OP-68: the person's first CMMS page */
  },
  ppcl: {
    name: <?= __js('hub.dial.ppcl_name') ?>,
    desc: <?= __js('hub.dial.ppcl_desc') ?>,
    hue: 155,
    path: '_ppcl/index.php'
  },
  pcm: {
    name: <?= __js('hub.dial.pcm_name') ?>,
    desc: <?= __js('hub.dial.pcm_desc') ?>,
    hue: 0,
    path: '_pcm/index.php'
  }
};

/* Angle for knob pointer per item index (0-3) */
const ANGLES = [0, 90, 180, 270]; // matches top, right, bottom, left

/* ═══════════ DOM refs ═══════════ */
const knobWrap    = document.getElementById('knobWrap');
const knobCap     = document.getElementById('knobCap');
const capIcon     = document.getElementById('capIcon');
const knobPointer = document.getElementById('knobPointer');
const moduleLabel = document.getElementById('moduleLabel');
const moduleName  = document.getElementById('moduleName');
const moduleDesc  = document.getElementById('moduleDesc');
const lockBadge   = document.getElementById('lockBadge');
const actionArea  = document.getElementById('actionArea');
const prompt      = document.getElementById('prompt');
const themeToggle = document.getElementById('themeToggle');
const items       = document.querySelectorAll('.mod-items li');
const radios      = document.querySelectorAll('.mod-items input[type="radio"]');

let currentModule = null;
let isOpen = false;

/* ═══════════ Theme ═══════════ */
function applyTheme(theme) {
  document.documentElement.setAttribute('data-theme', theme);
  themeToggle.textContent = theme === 'dark' ? '☀️' : '🌙';
  localStorage.setItem('wcc-theme', theme);
}
function toggleTheme() {
  const cur = document.documentElement.getAttribute('data-theme') || 'dark';
  applyTheme(cur === 'dark' ? 'light' : 'dark');
}
themeToggle.addEventListener('click', toggleTheme);

// Init theme
const savedTheme = localStorage.getItem('wcc-theme') || 'dark';
applyTheme(savedTheme);

/* ═══════════ Accent hue ═══════════ */
function setAccentHue(hue) {
  document.documentElement.style.setProperty('--accent-h', hue);
}

/* ═══════════ Knob open/close ═══════════ */
function openKnob() {
  isOpen = true;
  knobWrap.classList.add('open');
  prompt.style.display = 'none';
}
function closeKnob() {
  isOpen = false;
  knobWrap.classList.remove('open');
  if (!currentModule) {
    prompt.style.display = '';
    moduleLabel.classList.add('idle');
    moduleName.textContent = <?= __js('hub.dial.tap_the_knob') ?>;
    moduleDesc.textContent = <?= __js('hub.dial.select_module') ?>;
    lockBadge.classList.remove('show');
  }
}

knobCap.addEventListener('click', () => {
  if (isOpen) {
    // If a module is selected, just toggle closed/open
    if (currentModule) closeKnob();
    else closeKnob();
  } else {
    openKnob();
  }
});

/* ═══════════ Module selection ═══════════ */
function selectModule(key, index, save = true) {
  const mod = MODULES[key];
  if (!mod) return;
  if (!HUB_ALLOWED[key]) {
    moduleLabel.classList.remove('idle');
    moduleName.textContent = mod.name;
    moduleDesc.textContent = <?= __js('hub.dial.no_access') ?>;   /* was English, and named a page that moved (2026-10-28) */
    actionArea.classList.remove('visible');
    return;
  }

  currentModule = key;

  // Update accent
  setAccentHue(mod.hue);

  // Rotate knob pointer directly to ensure transition works
  knobPointer.style.transform = `rotate(${ANGLES[index]}deg)`;
  knobWrap.style.setProperty('--sel-glow', '1');

  // Set the cap icon
  const emoji = items[index].querySelector('.mod-ico').textContent;
  capIcon.textContent = emoji;
  capIcon.classList.add('has-icon');

  // Update selected state
  items.forEach(li => li.classList.remove('selected'));
  items[index].classList.add('selected');
  radios[index].checked = true;

  // Update label
  moduleLabel.classList.remove('idle');
  moduleName.textContent = mod.name;
  moduleDesc.textContent = mod.desc;
  lockBadge.classList.add('show');

  // Reveal Action Area (Enter Button)
  actionArea.classList.add('visible');
  prompt.style.display = 'none';

  // Persist
  if (save) {
    localStorage.setItem('wcc-module', key);
    localStorage.setItem('wcc-module-idx', index);
  }
}

/* ═══════════ Enter Module ═══════════ */
function enterCurrentModule() {
  if (currentModule && MODULES[currentModule] && HUB_ALLOWED[currentModule]) {
    window.location.href = MODULES[currentModule].path;
  }
}

/* ═══════════ Wire up radio clicks ═══════════ */
items.forEach((li, idx) => {
  const radio = li.querySelector('input');
  radio.addEventListener('change', () => {
    selectModule(li.dataset.module, idx);
  });
  // Also allow clicking the li itself
  li.addEventListener('click', (e) => {
    if (e.target.tagName !== 'INPUT') {
      radio.checked = true;
      radio.dispatchEvent(new Event('change'));
    }
    // Auto-close knob after selecting a module
    closeKnob();
  });

  // Add hover effects for category pop up
  li.addEventListener('mouseenter', () => {
    const mod = MODULES[li.dataset.module];
    if (mod) {
      moduleLabel.classList.remove('idle');
      moduleName.textContent = mod.name;
      moduleDesc.textContent = mod.desc;
      setAccentHue(mod.hue);
    }
  });

  li.addEventListener('mouseleave', () => {
    if (currentModule) {
      const curMod = MODULES[currentModule];
      moduleLabel.classList.remove('idle');
      moduleName.textContent = curMod.name;
      moduleDesc.textContent = curMod.desc;
      setAccentHue(curMod.hue);
    } else {
      moduleLabel.classList.add('idle');
      moduleName.textContent = <?= __js('hub.dial.tap_the_knob') ?>;
      moduleDesc.textContent = <?= __js('hub.dial.select_module') ?>;
      setAccentHue(220); // default accent
    }
  });
});

// Click outside to close
document.addEventListener('click', (e) => {
  if (isOpen && !knobWrap.contains(e.target)) {
    closeKnob();
  }
});

/* ═══════════ Unlock ═══════════ */
function unlockModule() {
  localStorage.removeItem('wcc-module');
  localStorage.removeItem('wcc-module-idx');
  currentModule = null;
  document.getElementById('unlockModal').classList.remove('active');
  items.forEach(li => li.classList.remove('selected'));
  radios.forEach(r => r.checked = false);
  actionArea.classList.remove('visible');
  capIcon.classList.remove('has-icon');
  setTimeout(() => { if (!currentModule) capIcon.textContent = ''; }, 400);
  closeKnob();
}

/* ═══════════ Init from localStorage ═══════════ */
(function init() {
  let savedModule = localStorage.getItem('wcc-module');
  const savedIdx  = parseInt(localStorage.getItem('wcc-module-idx'), 10);
  /* a device locked to a module that has since been renamed keeps its lock: DTMS became People &
     Competence (2026-10-01), in the same dial position */
  const RENAMED = { dtms: 'pcm' };
  if (savedModule && RENAMED[savedModule]) {
    savedModule = RENAMED[savedModule];
    localStorage.setItem('wcc-module', savedModule);
  }

  if (savedModule && MODULES[savedModule] && !isNaN(savedIdx)) {
    // Auto-open to saved module
    openKnob();
    setTimeout(() => selectModule(savedModule, savedIdx, false), 200);
  }
})();
</script>
</body>
</html>
