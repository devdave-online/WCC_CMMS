<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/* People & Competence - the sidebar's middle sections. Included by nav.php when a page sets
   $wcc_nav_module = 'pcm'; the sidebar's frame (brand, profile, notifications, theme, back to the
   hub) stays nav.php's own. Entries come from inc/pcm.php, the same list the landing tiles use. */
require_once __DIR__ . '/../inc/partial_only.php';
require_once __DIR__ . '/../inc/pcm.php';

$__pcm_pages = pcm_visible_pages();
foreach (PCM_SECTIONS as $__pcm_section):
    $__pcm_items = array_values(array_filter($__pcm_pages, static fn($p) => $p['section'] === $__pcm_section));
    if ($__pcm_items === []) { continue; }
?>
    <div class="nav-section"><?= __e('pcm.section.' . $__pcm_section) ?></div>
<?php foreach ($__pcm_items as $__pcm_p): ?>
    <a href="<?= htmlspecialchars((string)$__pcm_p['href'], ENT_QUOTES, 'UTF-8') ?>" class="wcc-nav-link <?= pcm_page_is_current($__pcm_p) ? 'active' : '' ?>">
        <span class="icon"><?= $__pcm_p['icon'] ?></span><span class="text"><?= __e('pcm.page.' . $__pcm_p['key']) ?></span>
    </a>
<?php endforeach; endforeach; ?>
