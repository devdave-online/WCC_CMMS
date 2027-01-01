<?php
/* Agent Access moved to People & Competence on 2026-10-20 (OP-86 phase C). Old links and bookmarks land there.
   Nothing is handled here: a POST is not replayed (its token belongs to the page that drew the form). */
$q = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: /_pcm/agent_access.php' . ($q !== '' ? '?' . $q : ''), true, 301);
exit;
