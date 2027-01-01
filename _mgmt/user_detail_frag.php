<?php
/* Moved 2026-10-01: the user detail panel now lives in People & Competence (/_pcm/person_frag.php). This address stays so bookmarks and
   old links keep working; it forwards the query string. */
$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: /_pcm/person_frag.php' . ($qs !== '' ? '?' . $qs : ''), true, 301);
exit;
