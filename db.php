<?php
/**
 * db.php - Database Connection Handler.
 *
 * F2: this used to hardcode 127.0.0.1 / workshop_db / root / empty password, complete
 * with a "Change this!" comment that nobody could act on without editing source. It now
 * delegates to inc/db.php, the single factory that reads WCC_DB_HOST/PORT/NAME/USER/PASS,
 * so the same code runs unchanged wherever the database actually lives.
 *
 * The contract is unchanged: ~40 files require this and expect $pdo afterwards, and they
 * still get it. The old error path echoed the raw PDO message as JSON, which leaked the
 * DSN to whoever asked; inc/db.php logs the detail and throws a generic RuntimeException
 * instead.
 */
require_once __DIR__ . '/inc/db.php';
$pdo = get_wcc_db_connection();
