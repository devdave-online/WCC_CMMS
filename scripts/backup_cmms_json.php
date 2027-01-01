<?php
require_once __DIR__ . '/../inc/cli_only.php';  // ops/QA script: never an HTTP endpoint
require_once __DIR__ . '/../inc/dbadmin.php';   /* the application's own connection and backup folder */

/* Until 2026-10-12 this script carried its own 127.0.0.1 / root / workshop_db and wrote to
   archive/json_backups: a site with its own WCC_DB_* settings backed up the wrong database, and
   archive/ does not ship - on a site mkdir() created it in the web root with no deny rule, next to
   a full dump that includes password hashes. backups/ ships with a deny-all .htaccess and holds
   the Admin Panel's dumps too. */
$backupDir = WCC_BACKUP_DIR . '/json';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0755, true);
}

$dateStamp = date('Ymd_His');
try {
    $pdo = get_wcc_db_connection();   /* exceptions on, associative rows - as before */
    
    // Fetch all table names dynamically
    $tables = [];
    $stmt = $pdo->query("SHOW TABLES");
    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
        $tables[] = $row[0];
    }
    
    $fullBackup = [];
    
    foreach ($tables as $t) {
        $stmt = $pdo->query("SELECT * FROM `$t`");
        $data = $stmt->fetchAll();
        $fullBackup[$t] = $data;
        
        // Save individual table backup
        $tableFile = $backupDir . "/{$t}_{$dateStamp}.json";
        file_put_contents($tableFile, json_encode($data, JSON_PRETTY_PRINT));
        echo "Backed up $t to $tableFile\n";
    }
    
    // Save combined backup
    $combinedFile = $backupDir . "/full_cmms_backup_{$dateStamp}.json";
    file_put_contents($combinedFile, json_encode($fullBackup, JSON_PRETTY_PRINT));
    echo "Combined backup saved to $combinedFile\n";
    
} catch (Exception $e) {
    echo "Backup failed: " . $e->getMessage() . "\n";
    exit(1);
}
