<?php
/* Moved 2026-10-01: roles & permissions now lives in People & Competence (/_pcm/roles.php). This address stays so bookmarks and
   old links keep working; it forwards the query string. */
$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: /_pcm/roles.php' . ($qs !== '' ? '?' . $qs : ''), true, 301);
exit;
