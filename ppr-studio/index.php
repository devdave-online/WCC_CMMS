<?php
/**
 * PPR Studio - retired 2026-10-14.
 *
 * The single-page studio (8,800 lines, kept in C:/xampp/_wcc_snapshots/release_20260927/files/ppr-studio/
 * index.php.before_retire) was rebuilt as server-rendered pages under /_ppr/. This file now answers old bookmarks,
 * documentation links and devices with a permanent redirect to the page that does the same job. Its ?view= values
 * are the studio's own (viewFromQuery/setTab): lower-cased and trimmed; unknown or none -> the module's start page
 * (the studio opened the hour board, which needs ppr.execute or ppr.supervise - the start page shows every holder of
 * ppr.view where to go). Nothing else is read and nothing is output.
 */
$view = strtolower(trim((string)($_GET['view'] ?? '')));
$map = [
    'logging'   => '/_ppr/logging.php',
    'operator'  => '/_ppr/logging.php',
    'collect'   => '/_ppr/logging.php',
    'data'      => '/_ppr/logging.php',     /* the studio's alias for the hour board - not the Data page */
    'dashboard' => '/_ppr/dashboard.php',
    'reports'   => '/_ppr/reports.php',
    'report'    => '/_ppr/reports.php',
    'archive'   => '/_ppr/archive.php',
    'archives'  => '/_ppr/archive.php',
    'planning'  => '/_ppr/schedule.php',
    'config'    => '/_ppr/catalog.php',
    'settings'  => '/_ppr/settings.php',
    'accounts'  => '/_ppr/integrations.php',
    'audit'     => '/_ppr/events.php',
];
header('Cache-Control: no-store');
header('Location: ' . ($map[$view] ?? '/_ppr/index.php'), true, 301);
exit;
