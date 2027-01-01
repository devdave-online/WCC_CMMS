<?php
/**
 * People & Competence - plant-wide exports as Excel files (inc/xlsx.php), each with the permission of the page
 * it comes from, each recorded in the audit trail.
 *
 *   /_pcm/export.php?what=matrix      people x skills, the validated level in each cell     pcm.people.view
 *   /_pcm/export.php?what=certs       every certification with its state and decision        pcm.people.view
 *   /_pcm/export.php?what=signatures  every training signature, voided ones marked           pcm.docs.approve
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_skills.php';
require_once __DIR__ . '/../inc/pcm_credentials.php';
require_once __DIR__ . '/../inc/xlsx.php';

$what = (string)($_GET['what'] ?? '');
$need = ['matrix' => 'pcm.people.view', 'certs' => 'pcm.people.view', 'signatures' => 'pcm.docs.approve'][$what] ?? null;
if ($need === null) {
    wcc_user_error(__('pcm.export.err_what'), '', 404);
}
require_perm($need);
$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$d = static fn($v): string => $v ? date('Y-m-d', (int)strtotime((string)$v)) : '';
$rows = [];

if ($what === 'matrix') {
    $skills = pcm_skills($pdo);
    $people = $pdo->query("SELECT user_id, username, COALESCE(NULLIF(TRIM(full_name), ''), username) AS name FROM users WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    $levels = [];
    foreach ($pdo->query('SELECT user_id, skill_id, level, valid_until FROM pcm_person_skills WHERE level > 0')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $levels[(int)$r['user_id']][(int)$r['skill_id']] = (int)$r['level'] . ($r['valid_until'] !== null && $r['valid_until'] < date('Y-m-d') ? ' (' . __('pcm.export.lapsed') . ')' : '');
    }
    $rows[] = array_merge([__('pcm.ladder.person'), __('pcm.record.f_username')], array_map(static fn($s) => $s['code'] . ' ' . $s['name'], array_values($skills)));
    foreach ($people as $p) {
        if (!isset($levels[(int)$p['user_id']])) { continue; }   /* people with no level at all add only empty rows */
        $row = [$p['name'], $p['username']];
        foreach (array_keys($skills) as $sid) { $row[] = $levels[(int)$p['user_id']][$sid] ?? ''; }
        $rows[] = $row;
    }
} elseif ($what === 'certs') {
    $lead = pcm_cred_lead_days($pdo);
    $rows[] = [__('pcm.ladder.person'), __('pcm.record.c_cert'), __('pcm.record.c_reference'), __('pcm.record.c_issuer'), __('pcm.record.c_issued'), __('pcm.record.c_expires'), __('pcm.record.c_state'), __('pcm.record.c_decided_by')];
    foreach ($pdo->query("SELECT c.*, t.name AS type_name, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS person, COALESCE(NULLIF(TRIM(x.full_name), ''), x.username) AS decided_by_name
                            FROM pcm_credentials c JOIN pcm_credential_types t ON t.type_id = c.type_id JOIN users u ON u.user_id = c.user_id
                            LEFT JOIN users x ON x.user_id = c.decided_by ORDER BY person, t.name, c.issued_on DESC")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $rows[] = [$c['person'], $c['type_name'], (string)$c['reference'], (string)$c['issuer'], $d($c['issued_on']), $d($c['expires_on']), __('pcm.cred.st.' . pcm_cred_state($c, $lead)['state']), (string)$c['decided_by_name']];
    }
} else {
    $rows[] = [__('pcm.ladder.person'), __('pcm.record.c_document'), __('pcm.record.c_version'), __('pcm.record.c_meaning'), __('pcm.record.c_signed_at'), __('pcm.record.c_record'), __('pcm.record.c_void')];
    foreach ($pdo->query("SELECT s.printed_name, s.meaning, s.signed_at, s.record_hash, s.legacy, s.voided_at, s.void_reason, v.major, v.minor, d.code, d.title
                            FROM pcm_signatures s JOIN pcm_doc_versions v ON v.version_id = s.version_id JOIN pcm_documents d ON d.document_id = v.document_id
                           ORDER BY s.signed_at DESC")->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $rows[] = [$s['printed_name'], $s['code'] . ' ' . $s['title'], (int)$s['major'] . '.' . (int)$s['minor'], __('pcm.doc.meaning.' . $s['meaning']), (string)$s['signed_at'],
                   (int)$s['legacy'] === 1 ? 'DTMS' : (string)$s['record_hash'], $s['voided_at'] ? $d($s['voided_at']) . ' ' . $s['void_reason'] : ''];
    }
}

pcm_audit($pdo, $self, 'pcm.export', 'pcm_export', $what, null, ['rows' => count($rows) - 1]);
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="pcm_' . $what . '_' . date('Y-m-d') . '.xlsx"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo wcc_xlsx_write($rows, ucfirst($what));
