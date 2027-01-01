<?php
/* Moved 2026-10-01: the monthly maintenance report is an Insights report, now _rpt/monthly_report.php,
   with every figure from the KPI engine (P3-48). This address stays so bookmarks and saved links keep
   working; it only forwards the period. */
$q = [];
foreach (['month', 'year'] as $k) {
    if (isset($_GET[$k]) && ctype_digit((string)$_GET[$k])) { $q[$k] = (int)$_GET[$k]; }
}
header('Location: /_rpt/monthly_report.php' . ($q ? '?' . http_build_query($q) : ''), true, 301);
exit;
