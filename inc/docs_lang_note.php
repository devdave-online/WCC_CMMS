<?php
/**
 * A reader whose language has no manual yet gets it in English and is told so, IN that language, at the top of the page.
 * Where the manual is translated (wcc_manual_translated(), inc/manual.php) there is no note.
 *
 * The manuals are public - no auth.php - so nothing started a session on them, wcc_locale() always
 * answered 'en', and a German user got neither German nor the note. wcc_docs_session() opens the
 * reader's EXISTING session (only when its cookie is present: an anonymous reader gets no empty
 * session) before inc/head.php reads the locale.
 */
require_once __DIR__ . '/csp.php';

if (!function_exists('wcc_docs_session')) {

function wcc_docs_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE && isset($_COOKIE[session_name()])) {
        require_once __DIR__ . '/session.php';
    }
    require_once __DIR__ . '/i18n.php';
    if (session_status() === PHP_SESSION_ACTIVE) {
        wcc_i18n_boot();
    }
}

function wcc_docs_lang_note(?string $locale = null): string
{
    require_once __DIR__ . '/manual.php';
    $loc = $locale ?? wcc_locale();
    if (wcc_manual_translated($loc)) { return ''; }
    return '<style nonce="' . WCC_CN . '">.docs-lang-note{margin:0 0 18px;padding:10px 14px;border-radius:8px;'
         . 'border:1px solid rgba(56,189,248,.35);background:rgba(56,189,248,.08);font-size:.92em;line-height:1.5}</style>'
         . '<div class="docs-lang-note" role="note" lang="' . htmlspecialchars($loc, ENT_QUOTES, 'UTF-8') . '" dir="'
         . htmlspecialchars(wcc_locale_dir($loc), ENT_QUOTES, 'UTF-8') . '">'
         . htmlspecialchars(__('docs.english_only'), ENT_QUOTES, 'UTF-8') . '</div>';
}

}
