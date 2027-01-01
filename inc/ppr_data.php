<?php
/**
 * Production Performance (PPR) - the module's data administration: full backup, restore from a backup, and
 * deleting data by scope. One implementation for the two doors to it: the rebuilt page _ppr/data.php and the
 * API files api/ppr/backup.php / api/ppr/flush.php (which the REST v1 gateway proxies to).
 *
 * Moved out of those two API files on 2026-10-13 for the rebuild, with their behaviour unchanged: the same
 * tables in the same order, the same rows in a backup, the same audit rows, the same messages. Functions here
 * return results and throw on a database failure; they never answer HTTP, echo or exit - the callers decide how
 * a refusal is shown (a JSON error there, a notice on the page).
 *
 * Who may and the confirmation (typed phrase + the person's own password through wcc_signin_reauth(), throttled)
 * are the callers' job, before any function here that deletes is called.
 */
require_once __DIR__ . '/ppr_core.php';
require_once __DIR__ . '/module_settings.php';

/** The phrase a restore must be confirmed with (compared without regard to case, as the API always has). */
const PPR_DATA_RESTORE_PHRASE = 'RESTORE BACKUP';

/** Delete scopes and the phrase each must be confirmed with. */
const PPR_DATA_FLUSH_PHRASES = [
    'records'   => 'FLUSH RECORDS',
    'hierarchy' => 'FLUSH HIERARCHY',
    'all'       => 'FLUSH ALL',
];

/** Tables included in backup, restore order (parents before children). */
function ppr_backup_tables(): array {
    return [
        /* ppr_meta is gone: PPR's settings are app_settings rows since E10 (migration 0034).
           They are still backed up and restored - see the 'settings' section below - because
           a restore that silently reset the retention window or the target band would be a
           data-loss bug dressed as a successful restore. */
        /* ppr_roles is gone too (migration 0039): roles are CMMS role_definitions, which a
           PPR backup never carried. An older export's ppr_roles section is ignored - restore
           walks this list, not the file's. */
        /* ppr_audit_log is gone: PPR's events are module='ppr' rows in the shared audit_log
           (E10, migration 0036). They are exported and restored in their own section below,
           so a backup still carries the trail it always did. */
        /* PARENTS FIRST - this order is what restore inserts in, and every foreign key here
           points at ppr_projects / ppr_shifts / ppr_lines / ppr_products. Until 2026-09-18
           ppr_lines came before ppr_projects, which lines.project_id forbids. */
        'ppr_projects',
        'ppr_shifts',
        'ppr_lines',
        'ppr_products',
        'ppr_breaks',
        /* added 2026-09-18 (G43): the downtime/scrap taxonomy and the per-shift line switches
           were never in a backup, so a restore onto a fresh install came back without them. */
        'ppr_reason_codes',
        'ppr_shift_line_state',
        'ppr_production_logs',
        'ppr_workblock_exceptions',
        'ppr_shift_plans',
        'ppr_schedule_rows',
    ];
}

/** Wipe order for a restore: children first, so it is exactly the export order reversed. */
function ppr_backup_wipe_order(): array {
    return array_reverse(ppr_backup_tables());
}

function ppr_backup_table_columns(PDO $pdo, string $table): array {
    $cols = $pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`')->fetchAll(PDO::FETCH_COLUMN);
    return array_map('strval', $cols ?: []);
}

/** @return array<string,int> rows per backed-up table */
function ppr_backup_counts(PDO $pdo): array {
    $out = [];
    foreach (ppr_backup_tables() as $t) {
        try {
            $out[$t] = (int)$pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
        } catch (Throwable $e) {
            $out[$t] = 0;
        }
    }
    return $out;
}

/** The backup document: every table above, PPR's settings and PPR's slice of the audit trail. */
function ppr_build_backup(PDO $pdo, array $actor): array {
    $tables = [];
    $counts = [];
    foreach (ppr_backup_tables() as $table) {
        $cols = ppr_backup_table_columns($pdo, $table);
        $rows = $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
        $tables[$table] = [
            'columns' => $cols,
            'rows' => $rows,
        ];
        $counts[$table] = count($rows);
    }
    return [
        'format' => 'ppr-backup',
        'version' => 1,
        'createdAt' => date('c'),
        'createdBy' => [
            'id' => $actor['id'] ?? null,
            'username' => $actor['username'] ?? null,
            'displayName' => $actor['displayName'] ?? null,
        ],
        'app' => 'PPR Studio',
        'tables' => $tables,
        /* PPR's own settings, which used to ride along as the ppr_meta table (E10). */
        'settings' => wcc_module_settings($pdo, 'ppr'),
        /* and its event trail, which used to ride along as the ppr_audit_log table (E10).
           Exported as rows rather than as a table because the table it now lives in holds
           the CMMS's and PPCL's events too, and a PPR backup has no business carrying those. */
        'audit' => $pdo->query("SELECT event_id, created_at, actor_ref, username, display_name,
                                       action, entity_type, entity_id, entity_label, summary, meta_json
                                  FROM audit_log WHERE module = 'ppr' ORDER BY log_id")->fetchAll(PDO::FETCH_ASSOC),
        'counts' => $counts,
        'excludes' => ['ppr_sessions'],
        /* Was "Contains password hashes and full operational data". The hashes part has
           been untrue since identity unified on the core `users` table and ppr_users was
           retired - this export covers ppr_* only, and holds no credentials. Saying it
           does invites the reader to discount the half that IS true. 2026-09-10. */
        'note' => 'Full PPR operational data (' . count(ppr_backup_tables()) . ' ppr_* tables). No credentials: accounts live in '
                . 'the core users table and are not exported here. Still private - keep offline.',
    ];
}

/** Where a copy of every export is kept (denied to the web by ppr-exports/.htaccess). */
function ppr_backup_export_dir(): string {
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'ppr-exports' . DIRECTORY_SEPARATOR . 'backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir;
}

/**
 * Export: build the backup, keep a copy under ppr-exports/backups, audit it (data.backup).
 *
 * @return array{ok:true, json:string, filename:string, savedPath:?string, counts:array<string,int>}|array{ok:false, error:string}
 */
function ppr_data_backup_export(PDO $pdo, array $actor): array {
    $backup = ppr_build_backup($pdo, $actor);
    $json = json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false) {
        return ['ok' => false, 'error' => __('ppr.data.err_failed_to_encode_backup')];
    }

    $stamp = date('Ymd_His');
    $fname = "ppr-backup_{$stamp}.json";
    $savedPath = null;
    $dir = ppr_backup_export_dir();
    if (is_dir($dir) && is_writable($dir)) {
        $full = $dir . DIRECTORY_SEPARATOR . $fname;
        if (@file_put_contents($full, $json) !== false) {
            $savedPath = 'ppr-exports/backups/' . $fname;
        }
    }

    $counts = $backup['counts'];
    $summary = sprintf(
        '%s exported full PPR backup · logs=%d products=%d projects=%d',
        $actor['username'] ?? 'master',
        $counts['ppr_production_logs'] ?? 0,
        $counts['ppr_products'] ?? 0,
        $counts['ppr_projects'] ?? 0
    );
    ppr_audit_log($pdo, [
        'action' => 'data.backup',
        'entityType' => 'system',
        'entityId' => $fname,
        'entityLabel' => 'PPR full backup',
        'summary' => $summary,
        'userId' => $actor['id'] ?? null,
        'username' => $actor['username'] ?? null,
        'displayName' => $actor['displayName'] ?? null,
        'meta' => [
            'filename' => $fname,
            'savedPath' => $savedPath,
            'counts' => $counts,
            'version' => 1,
        ],
    ]);
    return ['ok' => true, 'json' => $json, 'filename' => $fname, 'savedPath' => $savedPath, 'counts' => $counts];
}

/**
 * Read a backup from an uploaded file's text, a JSON string or an already decoded array.
 *
 * @return array{ok:true, backup:array}|array{ok:false, error:string}
 */
function ppr_data_parse_backup($raw): array {
    if (is_array($raw)) {
        $data = $raw;
    } else {
        $data = json_decode((string)$raw, true);
    }
    if (!is_array($data)) {
        return ['ok' => false, 'error' => __('ppr.data.err_invalid_backup_file_not_json')];
    }
    // Allow nested under "backup" key
    if (isset($data['backup']) && is_array($data['backup']) && ($data['format'] ?? '') !== 'ppr-backup') {
        $data = $data['backup'];
    }
    if (($data['format'] ?? '') !== 'ppr-backup') {
        return ['ok' => false, 'error' => __('ppr.data.err_not_a_ppr_backup_file_missing_format_ppr_backup')];
    }
    if (!isset($data['tables']) || !is_array($data['tables'])) {
        return ['ok' => false, 'error' => __('ppr.data.err_backup_file_has_no_tables_section')];
    }
    return ['ok' => true, 'backup' => $data];
}

/**
 * Replace every PPR table, PPR's settings it carries and PPR's audit trail with the backup's. One transaction;
 * throws (and rolls back) on any failure, including "no account would hold PPR integrations/data afterwards".
 */
function ppr_restore_from_backup(PDO $pdo, array $backup, array $actor): array {
    $before = ppr_backup_counts($pdo);
    $tablesData = $backup['tables'];

    /* Children first, derived from the export order so the two can never drift apart again.
       The old hand-written list named 6 of the 9 exported tables: a backup carrying workblock
       exceptions, shift plans or schedule rows hit a duplicate key on restore (G43). Settings
       are replaced from the backup's own section, not wiped here. */
    $wipeOrder = ppr_backup_wipe_order();

    $pdo->beginTransaction();
    try {
        /* OP-17: the attachments that name a WorkBlock, an exception or set-up that exists now. Whichever of them
           names nothing once the backup is in is removed with it below; the others stay, their rows came back. */
        try {
            $attachedBefore = $pdo->query("SELECT id FROM module_attachments WHERE module = 'ppr' AND (" . ppr_att_live_cond() . ')')
                ->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $attachedBefore = [];   /* a table missing on an old install: nothing is removed, the restore goes on */
        }
        foreach ($wipeOrder as $table) {
            try {
                $pdo->exec('DELETE FROM `' . $table . '`');
            } catch (Throwable $e) {
                // ignore missing
            }
        }
        /* Settings are restored from the backup's own section (E10). Anything the backup
           does not carry is left alone rather than deleted: an older export has no settings
           section, and wiping the live values for it would lose data the file never held. */
        $restoredSettings = 0;
        if (!empty($backup['settings']) && is_array($backup['settings'])) {
            foreach ($backup['settings'] as $k => $v) {
                if (!preg_match('/^[a-z0-9_]{1,80}$/', (string)$k)) { continue; }
                wcc_module_setting_set($pdo, 'ppr', (string)$k, (string)$v);
                $restoredSettings++;
            }
        }

        /* The event trail, restored into this module's slice of the shared table (E10). The
           existing PPR rows go first - the same "replace what this backup covers" rule the
           tables follow - and the CMMS's and PPCL's rows are never touched. */
        $restoredAudit = 0;
        if (!empty($backup['audit']) && is_array($backup['audit'])) {
            $pdo->prepare('DELETE FROM audit_log WHERE module = ?')->execute(['ppr']);
            $ins = $pdo->prepare("INSERT IGNORE INTO audit_log
                (module, event_id, created_at, actor_ref, username, display_name,
                 action, entity_type, entity_id, entity_label, summary, meta_json)
                VALUES ('ppr',?,?,?,?,?,?,?,?,?,?,?)");
            foreach ($backup['audit'] as $row) {
                if (!is_array($row)) { continue; }
                $ins->execute([
                    $row['event_id'] ?? null,
                    date('Y-m-d H:i:s', (int)strtotime((string)($row['created_at'] ?? 'now'))),
                    $row['actor_ref'] ?? null,
                    $row['username'] ?? null,
                    $row['display_name'] ?? null,
                    (string)($row['action'] ?? 'modify'),
                    (string)($row['entity_type'] ?? ''),
                    (string)($row['entity_id'] ?? ''),
                    $row['entity_label'] ?? null,
                    $row['summary'] ?? '',
                    $row['meta_json'] ?? null,
                ]);
                $restoredAudit++;
            }
        }

        $restored = [];
        foreach (ppr_backup_tables() as $table) {
            $chunk = $tablesData[$table] ?? null;
            if (!is_array($chunk)) {
                $restored[$table] = 0;
                continue;
            }
            $rows = $chunk['rows'] ?? [];
            if (!is_array($rows) || !$rows) {
                $restored[$table] = 0;
                continue;
            }
            $liveCols = ppr_backup_table_columns($pdo, $table);
            $liveSet = array_flip($liveCols);
            $n = 0;
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $useCols = [];
                $vals = [];
                foreach ($row as $col => $val) {
                    $col = (string)$col;
                    if (!isset($liveSet[$col])) continue; // skip unknown columns
                    $useCols[] = $col;
                    $vals[] = $val;
                }
                if (!$useCols) continue;
                $ph = implode(',', array_fill(0, count($useCols), '?'));
                $colSql = '`' . implode('`,`', $useCols) . '`';
                $sql = "INSERT INTO `{$table}` ({$colSql}) VALUES ({$ph})";
                $pdo->prepare($sql)->execute($vals);
                $n++;
            }
            $restored[$table] = $n;
        }

        // Ensure at least one master remains after restore
        $masters = ppr_count_cmms_mapped_role($pdo, 'master', true);
        if ($masters < 1) {
            throw new RuntimeException(__('ppr.data.err_no_master'));
        }

        // Drop all sessions so everyone re-logins with restored users
        try {
            $pdo->exec('DELETE FROM module_sessions WHERE module = \'ppr\'');
        } catch (Throwable $e) { /* ignore */ }

        /* OP-17: the attachments whose WorkBlock, exception or set-up the backup did not bring back */
        $att = [];
        foreach (array_chunk(array_map('strval', $attachedBefore), 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $still = $pdo->prepare("SELECT id FROM module_attachments WHERE module = 'ppr' AND id IN ($in) AND (" . ppr_att_live_cond() . ')');
            $still->execute($chunk);
            $gone = array_values(array_diff($chunk, array_map('strval', $still->fetchAll(PDO::FETCH_COLUMN))));
            if ($gone !== []) {
                $att = array_merge($att, ppr_attachments_take($pdo, 'id IN (' . implode(',', array_fill(0, count($gone), '?')) . ')', $gone));
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $files = ppr_attachment_files_remove($pdo, $att, $actor, 'data restore');

    $after = ppr_backup_counts($pdo);

    return [
        'before' => $before,
        'after' => $after,
        'restored' => $restored,
        'restoredSettings' => $restoredSettings,   // E10: settings are rows, not a table
        'restoredAudit' => $restoredAudit,         // E10: audit rows live in the shared table
        'backupCreatedAt' => $backup['createdAt'] ?? null,
        'backupVersion' => $backup['version'] ?? null,
        /* OP-17: attachments removed because their rows did not come back, and how many of their files went */
        'attachments' => ppr_attachments_meta($att) + ['filesRemoved' => $files['removed'], 'filesLeft' => count($files['left'])],
    ];
}

/**
 * Restore and audit it (data.restore). $extraMeta joins the audit row's meta (the upload's file name).
 *
 * @return array{summary:string, before:array, after:array, restored:array}
 */
function ppr_data_restore(PDO $pdo, array $backup, array $actor, array $extraMeta = []): array {
    $result = ppr_restore_from_backup($pdo, $backup, $actor);
    $summary = sprintf(
        '%s restored full PPR backup (from %s) · after logs=%d products=%d',
        $actor['username'] ?? 'master',
        $backup['createdAt'] ?? 'unknown date',
        $result['after']['ppr_production_logs'] ?? 0,
        $result['after']['ppr_products'] ?? 0
    );
    ppr_audit_log($pdo, [
        'action' => 'data.restore',
        'entityType' => 'system',
        'entityId' => 'restore',
        'entityLabel' => 'PPR full restore',
        'summary' => $summary,
        'userId' => $actor['id'] ?? null,
        'username' => $actor['username'] ?? null,
        'displayName' => $actor['displayName'] ?? null,
        'meta' => array_merge([
            'backupCreatedAt' => $backup['createdAt'] ?? null,
            'before' => $result['before'],
            'after' => $result['after'],
            'restored' => $result['restored'],
            'attachments' => $result['attachments'],
        ], $extraMeta),
    ]);
    return [
        'summary' => $summary,
        'before' => $result['before'],
        'after' => $result['after'],
        'restored' => $result['restored'],
    ];
}

/** A typed confirmation phrase, compared as the API always has: trimmed, without regard to case. */
function ppr_data_phrase_ok(string $typed, string $expected): bool {
    return strcasecmp(trim($typed), $expected) === 0;
}

/** Rows per area a delete reports before and after (the shape api/ppr/flush.php has always answered with). */
function ppr_data_flush_counts(PDO $pdo): array {
    $count = static function (string $table) use ($pdo): int {
        try {
            return (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    };
    /* audit rows are module-tagged rows in one table since E10, not a table of their own */
    $st = $pdo->prepare('SELECT COUNT(*) FROM audit_log WHERE module = ?');
    $st->execute(['ppr']);
    return [
        'logs' => $count('ppr_production_logs'),
        'lines' => $count('ppr_lines'),
        'projects' => $count('ppr_projects'),
        'products' => $count('ppr_products'),
        'shifts' => $count('ppr_shifts'),
        'breaks' => $count('ppr_breaks'),
        'audit' => (int)$st->fetchColumn(),
        'users' => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    ];
}

/** What each scope deletes, in words (the audit summary's and the API message's). */
function ppr_data_flush_scope_label(string $scope): string {
    return [
        'records' => 'WorkBlock production logs',
        'hierarchy' => 'lines, projects, products, shifts & breaks',
        'all' => 'full PPR data factory reset',
    ][$scope] ?? $scope;
}

/**
 * Delete PPR data by scope and audit it (data.flush). The caller has checked the permission, the phrase and the
 * password. Never deletes users, roles, sessions or settings; 'all' also clears PPR's audit rows, then records
 * the flush itself.
 *   records   - WorkBlocks, archived exceptions, shift plans, schedule rows
 *   hierarchy - breaks, products, projects, lines, shifts
 *   all       - both, and PPR's audit trail
 * Each scope also removes the attachments of what it deletes (ppr_data_flush_attachments(): rows in the same
 * transaction, files after the commit), recorded in the audit row's meta.
 *
 * @return array{ok:true, scope:string, scopeLabel:string, before:array, after:array, deleted:list<string>, kept:list<string>, summary:string}|array{ok:false, error:string}
 */
function ppr_data_flush(PDO $pdo, string $scope, array $actor): array {
    if (!isset(PPR_DATA_FLUSH_PHRASES[$scope])) {
        return ['ok' => false, 'error' => __('ppr.data.err_invalid_scope_use_records_hierarchy_or_all')];
    }
    $before = ppr_data_flush_counts($pdo);

    $pdo->beginTransaction();
    try {
        $deleted = [];
        /* the attachments of what this scope deletes, before it is deleted (rows now, files after the commit) */
        $att = ppr_data_flush_attachments($pdo, $scope);

        if ($scope === 'records' || $scope === 'all') {
            $pdo->exec('DELETE FROM ppr_production_logs');
            $pdo->exec('DELETE FROM ppr_workblock_exceptions');
            $pdo->exec('DELETE FROM ppr_shift_plans');
            $pdo->exec('DELETE FROM ppr_schedule_rows');
            $deleted[] = 'production_logs';
            $deleted[] = 'workblock_exceptions';
            $deleted[] = 'shift_plans';
            $deleted[] = 'schedule_rows';
        }

        if ($scope === 'hierarchy' || $scope === 'all') {
            // Children first
            $pdo->exec('DELETE FROM ppr_breaks');
            $pdo->exec('DELETE FROM ppr_products');
            $pdo->exec('DELETE FROM ppr_projects');
            $pdo->exec('DELETE FROM ppr_lines');
            $pdo->exec('DELETE FROM ppr_shifts');
            $deleted[] = 'breaks';
            $deleted[] = 'products';
            $deleted[] = 'projects';
            $deleted[] = 'lines';
            $deleted[] = 'shifts';
            /* a hierarchy-only flush leaves the WorkBlocks: they keep their old product/line ids as history */
        }

        if ($scope === 'all') {
            /* only this module's slice of the shared trail (E10) */
            $pdo->prepare('DELETE FROM audit_log WHERE module = ?')->execute(['ppr']);
            $deleted[] = 'audit_log_cleared';
        }
        if ($att !== []) { $deleted[] = 'attachments'; }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $files = ppr_attachment_files_remove($pdo, $att, $actor, 'data flush [' . $scope . ']');

    $after = ppr_data_flush_counts($pdo);
    $scopeLabel = ppr_data_flush_scope_label($scope);
    $kept = ['users', 'roles', 'sessions', 'meta'];

    $summary = sprintf(
        '%s ran data flush [%s] — wiped %s · before logs=%d products=%d lines=%d · after logs=%d products=%d lines=%d',
        $actor['username'] ?? 'master',
        $scope,
        $scopeLabel,
        $before['logs'],
        $before['products'],
        $before['lines'],
        $after['logs'],
        $after['products'],
        $after['lines']
    );

    ppr_audit_log($pdo, [
        'action' => 'data.flush',
        'entityType' => 'system',
        'entityId' => $scope,
        'entityLabel' => 'PPR data flush',
        'summary' => $summary,
        'userId' => $actor['id'] ?? null,
        'username' => $actor['username'] ?? null,
        'displayName' => $actor['displayName'] ?? null,
        'meta' => [
            'scope' => $scope,
            'deleted' => $deleted,
            'before' => $before,
            'after' => $after,
            'kept' => $kept,
            /* OP-17: the attachments removed with the data, rows and files */
            'attachments' => ppr_attachments_meta($att) + ['filesRemoved' => $files['removed'], 'filesLeft' => count($files['left'])],
        ],
    ]);

    $st = $pdo->prepare('SELECT COUNT(*) FROM audit_log WHERE module = ?');
    $st->execute(['ppr']);
    $after['audit'] = (int)$st->fetchColumn();

    return ['ok' => true, 'scope' => $scope, 'scopeLabel' => $scopeLabel, 'before' => $before, 'after' => $after,
            'deleted' => $deleted, 'kept' => $kept, 'summary' => $summary, 'attachmentsRemoved' => count($att)];
}

/* ================================================================================================ attachments */
/*
 * OP-17 (2026-10-14): PPR attachments (module_attachments, module 'ppr', written only by api/ppr/attachments.php: photos
 * and evidence of WorkBlocks, scrap, downtime) were left behind - rows and files in uploads/ppr/ - when the data page
 * deleted what they belonged to. A device names the entity freely (entityType / entityId; api/REST.md shows
 * entityType=log with the WorkBlock's id), so an attachment belongs to deleted data when its entity type is one of
 * the deleted kind, or its entity id is the id of a deleted row.
 */

/** entity types that name production records (the records scope deletes every row of them) */
const PPR_ATT_RECORD_TYPES = ['log', 'workblock', 'work_block', 'production_log', 'scrap', 'downtime', 'exception',
                              'shift_plan', 'plan', 'schedule', 'schedule_row'];
/** entity types that name set-up (the hierarchy scope deletes every row of them) */
const PPR_ATT_SETUP_TYPES = ['line', 'project', 'product', 'shift', 'break'];

/** SQL: the entity id is the id of a row of one of these tables (table names are this file's constants) */
function ppr_att_ids_in(array $tables, string $col = 'id'): string {
    $parts = [];
    foreach ($tables as $t) { $parts[] = "entity_id IN (SELECT `{$col}` FROM `{$t}`)"; }
    return implode(' OR ', $parts);
}

/** SQL: the entity type is one of these (a constant list of this file; compared like the column, without case) */
function ppr_att_types_in(array $types): string {
    return 'entity_type IN (' . implode(', ', array_map(static fn(string $t): string => "'" . $t . "'", $types)) . ')';
}

/**
 * The attachment rows a delete scope takes with it, deleted inside ppr_data_flush()'s transaction and returned for the
 * files to be removed after its commit:
 *   records   - of WorkBlocks and archived exceptions: a record entity type, or naming a WorkBlock or exception id
 *               (an exception keeps the id of the WorkBlock it archived, log_id)
 *   hierarchy - of lines, projects, products, shifts and breaks: a set-up entity type, or naming one of their ids
 *   all       - every PPR attachment
 *
 * @return list<array{id:string,filename:string,original_name:string}>
 */
function ppr_data_flush_attachments(PDO $pdo, string $scope): array {
    if ($scope === 'all') {
        return ppr_attachments_take($pdo, '1 = 1');
    }
    if ($scope === 'records') {
        return ppr_attachments_take($pdo, ppr_att_types_in(PPR_ATT_RECORD_TYPES) . ' OR '
            . ppr_att_ids_in(['ppr_production_logs', 'ppr_workblock_exceptions']) . ' OR ' . ppr_att_ids_in(['ppr_workblock_exceptions'], 'log_id'));
    }
    if ($scope === 'hierarchy') {
        return ppr_attachments_take($pdo, ppr_att_types_in(PPR_ATT_SETUP_TYPES) . ' OR '
            . ppr_att_ids_in(['ppr_breaks', 'ppr_products', 'ppr_projects', 'ppr_lines', 'ppr_shifts']));
    }
    return [];
}

/** SQL: the attachment names a row that exists now (a WorkBlock, an exception or set-up) */
function ppr_att_live_cond(): string {
    return ppr_att_ids_in(['ppr_production_logs', 'ppr_workblock_exceptions', 'ppr_breaks', 'ppr_products', 'ppr_projects', 'ppr_lines', 'ppr_shifts'])
        . ' OR ' . ppr_att_ids_in(['ppr_workblock_exceptions'], 'log_id');   /* a WorkBlock archived as an exception keeps its id there */
}

/**
 * Delete the PPR attachment rows matching $cond (SQL of this file, never request data) inside the caller's
 * transaction, and return them for the caller to audit and to pass to ppr_attachment_files_remove() AFTER its commit.
 * Rows are deleted by the ids read, so a row written meanwhile is never deleted without its file being known.
 *
 * @param list<string|int> $args
 * @return list<array{id:string,filename:string,original_name:string}>
 */
function ppr_attachments_take(PDO $pdo, string $cond, array $args = []): array {
    try {
        $st = $pdo->prepare("SELECT id, filename, original_name FROM module_attachments WHERE module = 'ppr' AND (" . $cond . ') FOR UPDATE');
        $st->execute($args);
    } catch (PDOException $e) {
        /* no attachments table at all (a database the module's schema never ran on, a scratch copy of the PPR
           tables): there is nothing to take. Any other failure - a missing PPR table included - is the caller's. */
        if ($e->getCode() === '42S02' && str_contains($e->getMessage(), '.module_attachments')) { return []; }
        throw $e;
    }
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = ['id' => (string)$r['id'], 'filename' => (string)$r['filename'], 'original_name' => (string)($r['original_name'] ?? '')];
    }
    foreach (array_chunk(array_column($rows, 'id'), 200) as $chunk) {
        $pdo->prepare("DELETE FROM module_attachments WHERE module = 'ppr' AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')')
            ->execute($chunk);
    }
    return $rows;
}

/**
 * What an audit row says about removed attachments: their ids and names (at most 50 listed).
 *
 * @param list<array{id:string,filename:string,original_name:string}> $rows
 * @return array{count:int,items:list<array{id:string,name:string}>}
 */
function ppr_attachments_meta(array $rows): array {
    $items = [];
    foreach (array_slice($rows, 0, 50) as $r) { $items[] = ['id' => $r['id'], 'name' => $r['original_name'] !== '' ? $r['original_name'] : $r['filename']]; }
    return ['count' => count($rows), 'items' => $items];
}

/**
 * Remove the files of attachment rows already deleted and committed. Only a file name the API itself writes
 * (<id>.<ext>) inside uploads/ppr/ is touched - never .htaccess, never a path. A file that is there and cannot be
 * removed is audited as attachment.file_left.
 *
 * @param list<array{id:string,filename:string,original_name:string}> $rows
 * @return array{removed:int,left:list<string>}
 */
function ppr_attachment_files_remove(PDO $pdo, array $rows, ?array $actor, string $context): array {
    $removed = 0;
    $left = [];
    if ($rows === []) { return ['removed' => 0, 'left' => []]; }
    $dir = ppr_upload_dir();
    foreach ($rows as $r) {
        $fn = $r['filename'];
        if (preg_match('/^[A-Za-z0-9_-]+\.[a-z0-9]{1,5}$/', $fn) !== 1) { $left[] = $fn; continue; }
        $path = $dir . DIRECTORY_SEPARATOR . $fn;
        if (!is_file($path)) { continue; }
        if (@unlink($path)) { $removed++; } else { $left[] = $fn; }
    }
    if ($left !== []) {
        try {
            ppr_audit_log($pdo, [
                'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
                'action' => 'attachment.file_left', 'entityType' => 'attachment', 'entityId' => '', 'entityLabel' => $context,
                'summary' => count($left) . ' attachment file(s) of ' . $context . ' could not be removed from uploads/ppr/',
                'meta' => ['files' => array_slice($left, 0, 50)],
            ]);
        } catch (Throwable $e) {
            error_log('[WCC ppr] attachment files left after ' . $context . ': ' . implode(', ', $left));
        }
    }
    return ['removed' => $removed, 'left' => $left];
}

/**
 * Delete one archived exception for good, with the attachments that belonged only to it: those naming the exception
 * or the WorkBlock it archived (log_id) and no row that still exists (ppr_att_live_cond(), the restore's rule). The
 * row and the attachment rows go in one transaction; the files after the commit. Audited as log.exception.purge,
 * naming the attachments. The caller checks ppr_can_manage_exceptions() - logs.php purgeException and the Reports
 * page both did, and both call this since 2026-10-14 (they deleted the row alone and left its attachments behind).
 *
 * @return array{ok:bool,status:int,error:string,attachments:int}
 */
function ppr_exception_purge(PDO $pdo, array $actor, string $excId): array {
    $excId = trim($excId);
    if ($excId === '') return ['ok' => false, 'status' => 400, 'error' => __('ppr.data.err_exceptionid_required'), 'attachments' => 0];
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, log_id FROM ppr_workblock_exceptions WHERE id = ? FOR UPDATE');
        $st->execute([$excId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $pdo->rollBack(); return ['ok' => false, 'status' => 404, 'error' => __('ppr.data.err_exception_not_found'), 'attachments' => 0]; }
        $pdo->prepare('DELETE FROM ppr_workblock_exceptions WHERE id = ?')->execute([$excId]);
        $owners = array_values(array_unique(array_filter([$excId, (string)($row['log_id'] ?? '')], static fn(string $s): bool => $s !== '')));
        $att = ppr_attachments_take($pdo, 'entity_id IN (' . implode(',', array_fill(0, count($owners), '?')) . ') AND NOT (' . ppr_att_live_cond() . ')', $owners);
        ppr_audit_log($pdo, [
            'action' => 'log.exception.purge',
            'entityType' => 'exception',
            'entityId' => $excId,
            'entityLabel' => $excId,
            'summary' => "{$actor['username']} permanently deleted exception {$excId}" . ($att !== [] ? ' and its ' . count($att) . ' attachment(s)' : ''),
            'userId' => $actor['id'],
            'username' => $actor['username'],
            'displayName' => $actor['displayName'],
            'meta' => $att !== [] ? ['attachments' => ppr_attachments_meta($att)] : null,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    ppr_attachment_files_remove($pdo, $att, $actor, 'exception ' . $excId);
    return ['ok' => true, 'status' => 200, 'error' => '', 'attachments' => count($att)];
}

/* ================================================================================================ settings */

/**
 * The settings the page _ppr/settings.php edits, as stored. retention_days and target_band_pct are not among them:
 * nothing ever enforced either, so the page no longer offers them - their stored values are left untouched.
 *
 * @return array{base_public_url:string,max_log_hours:int}
 */
function ppr_settings_current(PDO $pdo): array {
    $meta = ppr_get_meta($pdo);
    return ['base_public_url' => (string)$meta['basePublicUrl'], 'max_log_hours' => (int)$meta['maxLogHours']];
}

/**
 * Save the public base URL for report links (empty = derive it from the address the page was opened with) and the
 * longest a WorkBlock may log (1-16 hours). Audited as settings.update when something changed.
 *
 * @return array{ok:true,changed:bool}|array{ok:false,error:string}
 */
/**
 * OP-61 (David 2026-10-22: "make it a configurable feature, end user team will decide"): what the Live board shows,
 * on the page and in the API alike. 'projects' = a person's own projects (ppr.supervise sees all); 'floor' = every open
 * WorkBlock to everyone with ppr.view. '' = the site has not chosen yet: the page keeps its own-projects view and the
 * API its floor view, as before, and PPR Settings asks the site to choose. No default is picked for the site.
 */
const PPR_LIVE_SCOPES = ['projects', 'floor'];

function ppr_live_scope(PDO $pdo): string {
    require_once dirname(__DIR__) . '/inc/module_settings.php';
    $v = (string)(wcc_module_settings($pdo, 'ppr')['live_board_scope'] ?? '');
    return in_array($v, PPR_LIVE_SCOPES, true) ? $v : '';
}

/**
 * Set the Live board scope; audited old -> new. An unknown value is refused, never rounded.
 *
 * @return array{ok:true,changed:bool}|array{ok:false,error:string}
 */
function ppr_live_scope_save(PDO $pdo, array $actor, string $value): array {
    require_once __DIR__ . '/i18n.php';
    $value = trim($value);
    if (!in_array($value, PPR_LIVE_SCOPES, true)) {
        return ['ok' => false, 'error' => __('ppr.settings.err_live_scope')];
    }
    $before = ppr_live_scope($pdo);
    if ($before === $value) {
        return ['ok' => true, 'changed' => false];
    }
    wcc_module_settings_set($pdo, 'ppr', ['live_board_scope' => $value]);
    ppr_audit_log($pdo, [
        'action' => 'settings.update',
        'entityType' => 'settings',
        'entityId' => 'live_board_scope',
        'entityLabel' => 'PPR Live board scope',
        'summary' => ($actor['username'] ?? 'user') . " set the Live board to show: $value",
        'userId' => $actor['id'] ?? null,
        'username' => $actor['username'] ?? null,
        'displayName' => $actor['displayName'] ?? null,
        'meta' => ['before' => $before === '' ? 'not chosen' : $before, 'after' => $value],
    ]);
    return ['ok' => true, 'changed' => true];
}

function ppr_settings_save(PDO $pdo, array $actor, string $baseUrl, string $maxHours): array {
    require_once __DIR__ . '/i18n.php';
    $base = rtrim(trim($baseUrl), '/');
    if ($base !== '' && !ppr_valid_public_base($base)) {
        return ['ok' => false, 'error' => __('ppr.settings.err_url')];
    }
    if ($base !== '' && preg_match('#^https?://(localhost|127\.\d+\.\d+\.\d+)(/|:|$)#i', $base)) {
        /* ppr_public_base_url() ignores these - phones and other PCs cannot open them - so saving one would only mislead */
        return ['ok' => false, 'error' => __('ppr.settings.err_url_local')];
    }
    $maxHours = trim($maxHours);
    if (!ctype_digit($maxHours) || (int)$maxHours < 1 || (int)$maxHours > 16) {
        return ['ok' => false, 'error' => __('ppr.settings.err_hours')];
    }
    $before = ppr_settings_current($pdo);
    $after = ['base_public_url' => $base, 'max_log_hours' => (int)$maxHours];
    if ($before === $after) {
        return ['ok' => true, 'changed' => false];
    }
    wcc_module_settings_set($pdo, 'ppr', [
        'base_public_url' => $after['base_public_url'],
        'max_log_hours'   => (string)$after['max_log_hours'],
    ]);
    ppr_audit_log($pdo, [
        'action' => 'settings.update',
        'entityType' => 'settings',
        'entityId' => 'meta',
        'entityLabel' => 'PPR settings',
        'summary' => ($actor['username'] ?? 'user') . " updated PPR settings (maxLogHours={$after['max_log_hours']})",
        'userId' => $actor['id'] ?? null,
        'username' => $actor['username'] ?? null,
        'displayName' => $actor['displayName'] ?? null,
        'meta' => ['before' => $before, 'after' => $after],
    ]);
    return ['ok' => true, 'changed' => true];
}
