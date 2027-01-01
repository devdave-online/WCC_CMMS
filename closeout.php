<?php
require __DIR__ . '/auth.php';
$q = isset($_GET['id']) ? ('?id=' . rawurlencode((string)$_GET['id'])) : '';
header('Location: /_maint/closeout.php' . $q, true, 302);
exit;
