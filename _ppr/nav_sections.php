<?php
/* PPR - the sidebar's middle sections. Included by nav.php when a page sets $wcc_nav_module = 'ppr'; the frame
   (brand, profile, notifications, theme, back to the hub) stays nav.php's own. Entries come from inc/ppr.php, the
   same list the landing tiles use. */
require_once __DIR__ . '/../inc/partial_only.php';
require_once __DIR__ . '/../inc/ppr.php';

echo wcc_module_nav_html('ppr', PPR_SECTIONS, ppr_visible_pages());
