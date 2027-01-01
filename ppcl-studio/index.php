<?php
/**
 * PPCL Studio - retired 2026-10-14.
 *
 * The single-page studio (10,000 lines, kept in C:/xampp/_wcc_snapshots/release_20260927/files/ppcl-studio/
 * index.php.before_retire) was rebuilt as server-rendered pages under /_ppcl/. This file now answers old bookmarks,
 * documentation links and devices with a permanent redirect to the page that does the same job. Its ?view= values
 * are the studio's own (tabFromUrl: exact, case-sensitive); unknown or none -> the module's start page, as the
 * studio's own fallback (the dashboard) did. Nothing else is read and nothing is output.
 */
$view = (string)($_GET['view'] ?? '');
$map = [
    'dashboard' => '/_ppcl/index.php',
    'home'      => '/_ppcl/index.php',
    'config'    => '/_ppcl/structure.php',
    'execute'   => '/_ppcl/execute.php',
    'coverage'  => '/_ppcl/coverage.php',
    'analytics' => '/_ppcl/analytics.php',
    'records'   => '/_ppcl/records.php',
];
header('Cache-Control: no-store');
header('Location: ' . ($map[$view] ?? '/_ppcl/index.php'), true, 301);
exit;
