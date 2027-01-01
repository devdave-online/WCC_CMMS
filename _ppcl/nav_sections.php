<?php
/* PPCL - the sidebar's middle sections. Included by nav.php when a page sets $wcc_nav_module = 'ppcl'; the frame
   (brand, profile, notifications, theme, back to the hub) stays nav.php's own. Entries come from inc/ppcl.php, the
   same list the landing tiles use. */
require_once __DIR__ . '/../inc/partial_only.php';
require_once __DIR__ . '/../inc/ppcl.php';

echo wcc_module_nav_html('ppcl', PPCL_SECTIONS, ppcl_visible_pages());
