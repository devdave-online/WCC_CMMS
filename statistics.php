<?php
require __DIR__ . '/auth.php';
require_once __DIR__ . '/rbac.php';
require_perm('view_statistics');
header('Location: /_rpt/statistics.php', true, 302);
exit;
