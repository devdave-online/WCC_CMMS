<?php
/**
 * Process Parameters (PPCL) - deleting the module's data by scope. One implementation for the page _ppcl/data.php
 * and the API file api/ppcl/flush.php (which the REST v1 gateway proxies to).
 *
 * Moved out of api/ppcl/flush.php on 2026-10-13 for the rebuild. The record counter (app_settings ppcl.record_seq)
 * ONLY GROWS (David, 2026-10-14): deleting records, the configuration or "all" no longer sets it back to 0 - it
 * did, so the next record reused PPCL-00001 while earlier numbers could still exist on paper or in exports. The one
 * way back to 0 is the separate FULL reset (scope 'full', page-only: everything 'all' deletes, then the counter),
 * confirmed with its own phrase and the person's password like every delete - and only for an Admin (role_level
 * exactly 4, ppcl_data_full_reset_actor(); David, 2026-10-14), which ppcl_data_flush() checks itself.
 *
 * Functions here return results and throw on a database failure; they never answer HTTP, echo or exit. The
 * permission (ppcl.data), the typed phrase and the person's password are checked by the callers first.
 */
require_once __DIR__ . '/ppcl_core.php';
/* the attachment helpers (OP-17): a delete removes the attachments of what it deletes, rows and files */
require_once __DIR__ . '/ppcl_records.php';

/** Delete scopes and the phrase each must be confirmed with (compared without regard to case). */
const PPCL_DATA_FLUSH_PHRASES = [
    'records'   => 'FLUSH RECORDS',
    'hierarchy' => 'FLUSH HIERARCHY',
    'all'       => 'FLUSH ALL',
];
/** The full reset (page-only, not one of the API's scopes): everything 'all' deletes, and the record counter to 0. */
const PPCL_DATA_FULL_RESET_PHRASE = 'FULL RESET';

/**
 * Who may run the full reset (David, 2026-10-14: "own password, Admin role only"): the account itself, read from the
 * users table - active, holding ppcl.data, and role_level EXACTLY 4. Never ">= 4": custom roles sit at levels 5-7,
 * ABOVE Admin's 4 (role_level is an identifier, not a rank - a >= test here handed them the reset). Null for anyone
 * else, a device key included (its id is not a user id).
 * @return array<string,mixed>|null the account as the module sees it, with userId and roleLevel
 */
function ppcl_data_full_reset_actor(PDO $pdo, int|string $userId): ?array {
    $id = (string)$userId;
    if (!ctype_digit($id) || (int)$id <= 0) return null;
    $st = $pdo->prepare('SELECT * FROM users WHERE user_id = ?');
    $st->execute([(int)$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || (int)$row['role_level'] !== 4 || !ppcl_cmms_row_active($row)) return null;
    $u = ppcl_user_from_cmms_row($row);
    if (!ppcl_user_has_perm($u, 'ppcl.data')) return null;
    $u['userId'] = (int)$row['user_id'];
    $u['roleLevel'] = 4;
    return $u;
}

/** A typed confirmation phrase, compared as the API always has: trimmed, without regard to case. */
function ppcl_data_phrase_ok(string $typed, string $expected): bool {
    return strcasecmp(trim($typed), $expected) === 0;
}

/** Rows per area a delete reports before and after (the shape api/ppcl/flush.php has always answered with). */
function ppcl_data_counts(PDO $pdo): array {
    $count = static function (string $table) use ($pdo): int {
        try {
            return (int)$pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    };
    /* audit rows are module-tagged rows in one table since E10, not a table of their own */
    $st = $pdo->prepare('SELECT COUNT(*) FROM audit_log WHERE module = ?');
    $st->execute(['ppcl']);
    return [
        'buildings' => $count('ppcl_s_buildings'),
        'projects' => $count('ppcl_s_projects'),
        'families' => $count('ppcl_s_product_families'),
        'products' => $count('ppcl_s_products'),
        'processes' => $count('ppcl_s_processes'),
        'templates' => $count('ppcl_s_config_templates'),
        'lines' => $count('ppcl_s_production_lines'),
        'records' => $count('ppcl_s_records'),
        'drafts' => $count('ppcl_s_drafts'),
        'audit' => (int)$st->fetchColumn(),
    ];
}

/** What each scope deletes, in words (the audit summary's and the API message's). */
function ppcl_data_scope_label(string $scope): string {
    return [
        'records' => 'execution records & drafts',
        'hierarchy' => 'hierarchy, templates & lines',
        'all' => 'all PPCL data',
        'full' => 'full PPCL reset incl. the record counter',
    ][$scope] ?? $scope;
}

/**
 * Delete PPCL data by scope and audit it (data.flush). Never deletes users, roles or sessions.
 *   records   - records and drafts (the record counter is kept: it only grows)
 *   hierarchy - configurations, products, families, projects, buildings, templates, lines, and drafts
 *   all       - both, and PPCL's audit trail (then the flush itself is recorded); the counter is kept
 *   full      - everything 'all' deletes AND the record counter back to 0 (the page's "Full reset" only)
 * Each scope also removes the attachments of what it deletes (ppcl_data_flush_attachments(): rows in the same
 * transaction, files after the commit), recorded in the audit row's meta.
 *
 * @return array{ok:true, scope:string, scopeLabel:string, before:array, after:array, deleted:list<string>, kept:list<string>, summary:string}|array{ok:false, error:string}
 */
function ppcl_data_flush(PDO $pdo, string $scope, array $actor, string $pathLabel = 'Configurator · Accounts · Danger zone'): array {
    if (!isset(PPCL_DATA_FLUSH_PHRASES[$scope]) && $scope !== 'full') {
        return ['ok' => false, 'error' => __('ppcl.data.err_invalid_scope_use_records_hierarchy_or_all')];
    }
    $full = $scope === 'full';
    /* the full reset is an Admin's alone, checked here as well as on the page: a caller that passes some other actor
       (an API's ppcl_current_user(), a device key, a custom role) is refused before anything is deleted */
    if ($full && ppcl_data_full_reset_actor($pdo, (string)($actor['id'] ?? '')) === null) {
        return ['ok' => false, 'error' => __('ppcl.data.err_the_full_reset_is_for_an_admin_only_role_level_4_with_e96b')];
    }
    $before = ppcl_data_counts($pdo);

    $pdo->beginTransaction();
    try {
        $deleted = [];
        /* the attachments of what this scope deletes, before it is deleted (rows now, files after the commit) */
        $att = ppcl_data_flush_attachments($pdo, $scope);

        if ($scope === 'records' || $scope === 'all' || $full) {
            $pdo->exec('DELETE FROM ppcl_s_records');
            $pdo->exec('DELETE FROM ppcl_s_drafts');
            $pdo->exec('DELETE FROM ppcl_s_override_requests');   /* X-10: the runs' approval requests go with the runs */
            $deleted[] = 'records';
            $deleted[] = 'drafts';
            $deleted[] = 'approval_requests';
            /* the counter only grows (2026-10-14) - only the full reset starts numbering again */
            if ($full) {
                $pdo->prepare('UPDATE app_settings SET setting_value = ? WHERE setting_key = ?')
                    ->execute(['0', 'ppcl.record_seq']);
                $deleted[] = 'record_seq→0';
            }
        }

        if ($scope === 'hierarchy' || $scope === 'all' || $full) {
            /* Children first - the foreign keys ARE enforced (0027, RESTRICT). The lines were deleted after the
               buildings, so every one of these scopes failed with 1451 as soon as a line belonged to a building
               (fk_ppcl_s_production_lines_building_id; found by the full reset's proof, 2026-10-14). */
            $pdo->exec('DELETE FROM ppcl_s_processes');
            $pdo->exec('DELETE FROM ppcl_s_products');
            $pdo->exec('DELETE FROM ppcl_s_product_families');
            $pdo->exec('DELETE FROM ppcl_s_projects');
            $pdo->exec('DELETE FROM ppcl_s_production_lines');
            $pdo->exec('DELETE FROM ppcl_s_buildings');
            $pdo->exec('DELETE FROM ppcl_s_config_templates');
            if ($scope === 'hierarchy') {
                // Hierarchy flush also drops in-progress drafts (they reference process ids)
                $pdo->exec('DELETE FROM ppcl_s_drafts');
                $pdo->exec('DELETE FROM ppcl_s_override_requests');   /* X-10: and the approval requests of those runs */
                $deleted[] = 'drafts';
                $deleted[] = 'approval_requests';
            }
            $deleted[] = 'hierarchy';
            $deleted[] = 'templates';
            $deleted[] = 'lines';
        }

        if ($scope === 'all' || $full) {
            // Clear event history so DB is immaculate, then re-log this flush
            /* only this module's slice of the shared trail (E10) */
            $pdo->prepare('DELETE FROM audit_log WHERE module = ?')->execute(['ppcl']);
            $deleted[] = 'audit_log_cleared';
        }
        if ($att !== []) { $deleted[] = 'attachments'; }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $files = ppcl_attachment_files_remove($pdo, $att, $actor, 'data flush [' . $scope . ']');

    $after = ppcl_data_counts($pdo);
    $scopeLabel = ppcl_data_scope_label($scope);
    $kept = ['users', 'roles', 'sessions'];

    $summary = sprintf(
        '%s ran data flush [%s] — wiped %s · before records=%d processes=%d buildings=%d · after records=%d processes=%d buildings=%d',
        $actor['username'] ?? 'master',
        $scope,
        $scopeLabel,
        $before['records'],
        $before['processes'],
        $before['buildings'],
        $after['records'],
        $after['processes'],
        $after['buildings']
    );

    ppcl_audit_log($pdo, [
        'action' => $full ? 'data.full_reset' : 'data.flush',
        'entityType' => 'system',
        'entityId' => $scope,
        'entityLabel' => 'PPCL data flush',
        'pathLabel' => $pathLabel,
        'summary' => $summary,
        'userId' => $actor['id'] ?? null,
        'username' => $actor['username'] ?? null,
        'displayName' => $actor['displayName'] ?? null,
        'oldValue' => $before,
        'newValue' => $after,
        'meta' => [
            'scope' => $scope,
            'deleted' => $deleted,
            'kept' => $kept,
            /* OP-17: the attachments removed with the data, rows and files */
            'attachments' => ppcl_attachments_meta($att) + ['filesRemoved' => $files['removed'], 'filesLeft' => count($files['left'])],
        ],
    ]);

    $st = $pdo->prepare('SELECT COUNT(*) FROM audit_log WHERE module = ?');
    $st->execute(['ppcl']);
    $after['audit'] = (int)$st->fetchColumn();

    return ['ok' => true, 'scope' => $scope, 'scopeLabel' => $scopeLabel, 'before' => $before, 'after' => $after,
            'deleted' => $deleted, 'kept' => $kept, 'summary' => $summary, 'attachmentsRemoved' => count($att)];
}

/**
 * The attachment rows a delete scope takes with it (OP-17, 2026-10-14), deleted inside ppcl_data_flush()'s transaction
 * and returned for the files to be removed after its commit:
 *   records   - the attachments of records and drafts: entity type 'record' or 'draft', or naming a record's id
 *   hierarchy - the attachments of the configuration it deletes: a hierarchy entity type, or naming one of its ids,
 *               and of drafts (the hierarchy scope deletes them too)
 *   all, full - every PPCL attachment
 *
 * @return list<array{id:string,filename:string,original_name:string}>
 */
function ppcl_data_flush_attachments(PDO $pdo, string $scope): array {
    if ($scope === 'all' || $scope === 'full') {
        return ppcl_attachments_take($pdo, '1 = 1');
    }
    if ($scope === 'records') {
        return ppcl_attachments_take($pdo, "entity_type IN ('record', 'draft') OR entity_id IN (SELECT id FROM ppcl_s_records)");
    }
    if ($scope === 'hierarchy') {
        $ids = [];
        foreach (['ppcl_s_buildings', 'ppcl_s_projects', 'ppcl_s_product_families', 'ppcl_s_products', 'ppcl_s_processes',
                  'ppcl_s_production_lines', 'ppcl_s_config_templates'] as $t) {
            $ids[] = "entity_id IN (SELECT id FROM {$t})";
        }
        return ppcl_attachments_take($pdo, "entity_type IN ('draft', 'building', 'project', 'family', 'product_family', 'product', 'process',"
            . " 'configuration', 'template', 'line', 'production_line') OR " . implode(' OR ', $ids));
    }
    return [];
}

/* ================================================================================================ settings */

/**
 * The settings the page _ppcl/settings.php shows: the record counter (read-only - the server numbers each record
 * from it) and how many years a record is kept (retentionUntil on every record registered from now on).
 *
 * @return array{record_seq:int,retention_years:int}
 */
function ppcl_settings_current(PDO $pdo): array {
    require_once __DIR__ . '/module_settings.php';
    return [
        'record_seq' => (int)wcc_module_setting($pdo, 'ppcl', 'record_seq', '0'),
        'retention_years' => max(1, (int)wcc_module_setting($pdo, 'ppcl', 'retention_years', '15')),
    ];
}

/**
 * Save the retention period (1-30 years). Audited as settings.update when it changed. The counter is never written here.
 *
 * @return array{ok:true,changed:bool}|array{ok:false,error:string}
 */
function ppcl_settings_save(PDO $pdo, array $actor, string $years): array {
    require_once __DIR__ . '/i18n.php';
    require_once __DIR__ . '/module_settings.php';
    $years = trim($years);
    if (!ctype_digit($years) || (int)$years < 1 || (int)$years > 30) {
        return ['ok' => false, 'error' => __('ppcl.settings.err_years')];
    }
    $before = ppcl_settings_current($pdo)['retention_years'];
    $after = (int)$years;
    if ($before === $after) {
        return ['ok' => true, 'changed' => false];
    }
    wcc_module_setting_set($pdo, 'ppcl', 'retention_years', (string)$after);
    ppcl_audit_log($pdo, [
        'action' => 'settings.update',
        'entityType' => 'settings',
        'entityId' => 'meta',
        'entityLabel' => 'PPCL settings',
        'fieldName' => 'retention_years',
        'oldValue' => (string)$before,
        'newValue' => (string)$after,
        'summary' => ($actor['username'] ?? 'user') . " changed the PPCL record retention from {$before} to {$after} years",
        'userId' => $actor['id'] ?? null,
        'username' => $actor['username'] ?? null,
        'displayName' => $actor['displayName'] ?? null,
    ]);
    return ['ok' => true, 'changed' => true];
}
