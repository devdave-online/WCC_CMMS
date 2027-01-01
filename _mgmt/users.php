<?php
/* Moved 2026-10-01: user management now lives in People & Competence (/_pcm/people.php). This address stays so bookmarks and
   old links keep working; it forwards the query string. */
$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: /_pcm/people.php' . ($qs !== '' ? '?' . $qs : ''), true, 301);
exit;
