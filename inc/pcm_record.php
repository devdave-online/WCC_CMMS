<?php
/**
 * inc/pcm_record.php - People & Competence: a person's competence record, as documented information.
 *
 * ISO 9001:2015 7.2 d) asks an organisation to "retain appropriate documented information as evidence of
 * competence" (IATF 16949 7.2.2 adds on-the-job training). This gathers that evidence for one person, from the
 * records PCM keeps - never re-typed: the validated skill levels (who validated, when, until when, qualified
 * today by the one rule pcm_skill_unmet), certifications with their decision, every training signature
 * (voided ones shown as such, DTMS's carried over as legacy), open training, hours of real work by skill
 * (the proficiency ladder) and current responsibilities.
 *
 * One builder, two outputs: the controlled printout (_pcm/record.php) and the spreadsheet (?format=xlsx).
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pcm_skills.php';
require_once __DIR__ . '/pcm_credentials.php';
require_once __DIR__ . '/pcm_experience.php';
require_once __DIR__ . '/pcm_resp.php';

/** May $viewer see $userId's record? Themselves; or anyone who may see other people (as _pcm/person.php). */
function pcm_record_may_view(int $viewer, int $userId): bool
{
    return $viewer === $userId || can('pcm.people.view') || can('manage_users');
}

/**
 * @return array{person:array, skills:list<array>, certs:list<array>, signed:list<array>, open:list<array>, hours:array, resp:list<array>}|null
 */
function pcm_record(PDO $pdo, int $userId): ?array
{
    $st = $pdo->prepare("SELECT u.user_id, u.username, u.full_name, u.badge_number, u.role_level, u.status, u.department, u.created_at,
                                w.name AS workshop_name
                           FROM users u LEFT JOIN workshops w ON w.workshop_id = u.workshop_id WHERE u.user_id = ?");
    $st->execute([$userId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) { return null; }
    $p['role_name'] = get_role_name((int)$p['role_level']);

    $p['name'] = trim((string)$p['full_name']) !== '' ? (string)$p['full_name'] : (string)$p['username'];

    $today = date('Y-m-d');
    $prereq = pcm_skill_prereqs($pdo);
    $held = pcm_cred_valid_types($pdo, [$userId], $today)[$userId] ?? [];   /* [type_id => true] */

    $sk = $pdo->prepare("SELECT ps.level, ps.valid_until, ps.assessed_at, s.skill_id, s.code, s.name, s.critical, s.target_level,
                                COALESCE(NULLIF(TRIM(a.full_name), ''), a.username) AS assessor
                           FROM pcm_person_skills ps JOIN pcm_skills s ON s.skill_id = ps.skill_id AND s.active = 1
                           LEFT JOIN users a ON a.user_id = ps.assessed_by
                          WHERE ps.user_id = ? AND ps.level > 0 ORDER BY s.name");
    $sk->execute([$userId]);
    $skills = [];
    foreach ($sk->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $why = pcm_skill_unmet($r, (int)$r['level'], $r['valid_until'], $prereq[(int)$r['skill_id']] ?? [], $held, $today);
        $r['qualified'] = $why === [];
        $r['why'] = $why;
        $skills[] = $r;
    }

    $cr = $pdo->prepare("SELECT c.*, t.name AS type_name, COALESCE(NULLIF(TRIM(d.full_name), ''), d.username) AS decided_by_name
                           FROM pcm_credentials c JOIN pcm_credential_types t ON t.type_id = c.type_id LEFT JOIN users d ON d.user_id = c.decided_by
                          WHERE c.user_id = ? ORDER BY t.name, c.issued_on DESC");
    $cr->execute([$userId]);
    $lead = pcm_cred_lead_days($pdo);
    $certs = [];
    foreach ($cr->fetchAll(PDO::FETCH_ASSOC) as $c) { $c['state'] = pcm_cred_state($c, $lead, $today)['state']; $certs[] = $c; }

    $sg = $pdo->prepare("SELECT s.signature_id, s.meaning, s.signed_at, s.printed_name, s.record_hash, s.legacy, s.voided_at, s.void_reason, s.evaluation,
                                v.major, v.minor, d.code, d.title
                           FROM pcm_signatures s JOIN pcm_doc_versions v ON v.version_id = s.version_id JOIN pcm_documents d ON d.document_id = v.document_id
                          WHERE s.user_id = ? AND s.meaning IN ('read', 'trainer') ORDER BY s.signed_at DESC");
    $sg->execute([$userId]);
    $signed = $sg->fetchAll(PDO::FETCH_ASSOC);

    $op = $pdo->prepare("SELECT a.kind, a.due_on, a.assigned_at, v.major, v.minor, d.code, d.title
                           FROM pcm_assignments a JOIN pcm_doc_versions v ON v.version_id = a.version_id JOIN pcm_documents d ON d.document_id = v.document_id
                          WHERE a.user_id = ? AND a.status = 'open' ORDER BY (a.due_on IS NULL), a.due_on, a.assigned_at");
    $op->execute([$userId]);
    $open = $op->fetchAll(PDO::FETCH_ASSOC);

    $hours = ['career' => null, 'skills' => []];
    $names = array_column(pcm_skills($pdo, true), 'name', 'skill_id');
    foreach (pcm_experience_of($pdo, $userId) as $sid => $r) {
        if ((int)$sid === 0) { $hours['career'] = $r; continue; }
        if ((int)$r['minutes'] > 0) { $hours['skills'][] = ['name' => (string)($names[$sid] ?? '#' . $sid)] + $r; }
    }

    $opts = pcm_resp_scope_options($pdo);
    $resp = [];
    foreach (pcm_resp_rows($pdo, null, null, $userId, true) as $r) {
        $r['scope_label'] = pcm_resp_scope_label($r['scope_type'], $r['scope_ref'], $opts);
        $resp[] = $r;
    }
    return ['person' => $p, 'skills' => $skills, 'certs' => $certs, 'signed' => $signed, 'open' => $open, 'hours' => $hours, 'resp' => $resp];
}

/** The record as spreadsheet rows: one sheet, a titled block per section (the header row is the title). */
function pcm_record_rows(array $rec): array
{
    $d = static fn($v): string => $v ? wcc_date('Y-m-d', (int)strtotime((string)$v)) : '';
    $p = $rec['person'];
    $rows = [[__('pcm.record.title') . ' — ' . $p['name'], '', '', '', '', '', '', '']];
    $rows[] = [__('pcm.record.f_username'), $p['username'], __('pcm.record.f_badge'), (string)$p['badge_number'], __('pcm.record.f_role'), $p['role_name'], __('pcm.record.f_workshop'), (string)$p['workshop_name']];
    $rows[] = [__('pcm.record.generated'), date('Y-m-d H:i'), '', '', '', '', '', ''];
    $rows[] = [];
    $rows[] = [__('pcm.record.skills'), __('pcm.record.c_level'), __('pcm.record.c_target'), __('pcm.record.c_validated_by'), __('pcm.record.c_validated_on'), __('pcm.record.c_valid_until'), __('pcm.record.c_qualified'), __('pcm.record.c_critical')];
    foreach ($rec['skills'] as $s) {
        $rows[] = [$s['code'] . ' ' . $s['name'], (int)$s['level'] . ' ' . pcm_level_name((int)$s['level']), (int)$s['target_level'], (string)$s['assessor'], $d($s['assessed_at']), $d($s['valid_until']),
                   __($s['qualified'] ? 'pcm.record.yes' : 'pcm.record.no'), (int)$s['critical'] === 1 ? __('pcm.record.yes') : ''];
    }
    $rows[] = [];
    $rows[] = [__('pcm.record.certs'), __('pcm.record.c_reference'), __('pcm.record.c_issuer'), __('pcm.record.c_issued'), __('pcm.record.c_expires'), __('pcm.record.c_state'), __('pcm.record.c_decided_by'), ''];
    foreach ($rec['certs'] as $c) {
        $rows[] = [$c['type_name'], (string)$c['reference'], (string)$c['issuer'], $d($c['issued_on']), $d($c['expires_on']), __('pcm.cred.st.' . $c['state']), (string)$c['decided_by_name'], ''];
    }
    $rows[] = [];
    $rows[] = [__('pcm.record.signed'), __('pcm.record.c_version'), __('pcm.record.c_meaning'), __('pcm.record.c_signed_at'), __('pcm.record.c_record'), __('pcm.record.c_void'), '', ''];
    foreach ($rec['signed'] as $s) {
        $rows[] = [$s['code'] . ' ' . $s['title'], (int)$s['major'] . '.' . (int)$s['minor'], __('pcm.doc.meaning.' . $s['meaning']), (string)$s['signed_at'],
                   (int)$s['legacy'] === 1 ? 'DTMS' : substr((string)$s['record_hash'], 0, 16), $s['voided_at'] ? __('pcm.record.voided', ['reason' => (string)$s['void_reason']]) : '', '', ''];
    }
    $rows[] = [];
    $rows[] = [__('pcm.record.open'), __('pcm.record.c_version'), __('pcm.record.c_kind'), __('pcm.record.c_due'), '', '', '', ''];
    foreach ($rec['open'] as $o) {
        $rows[] = [$o['code'] . ' ' . $o['title'], (int)$o['major'] . '.' . (int)$o['minor'], __('pcm.doc.kind.' . $o['kind']), $d($o['due_on']), '', '', '', ''];
    }
    $rows[] = [];
    $rows[] = [__('pcm.record.hours'), __('pcm.record.c_hours'), __('pcm.record.c_recent'), '', '', '', '', ''];
    if ($rec['hours']['career'] !== null) {
        $rows[] = [__('pcm.ladder.career'), round((int)$rec['hours']['career']['minutes'] / 60, 1), round((int)$rec['hours']['career']['recent_minutes'] / 60, 1), '', '', '', '', ''];
    }
    foreach ($rec['hours']['skills'] as $h) { $rows[] = [$h['name'], round((int)$h['minutes'] / 60, 1), round((int)$h['recent_minutes'] / 60, 1), '', '', '', '', '']; }
    $rows[] = [];
    $rows[] = [__('pcm.record.resp'), __('pcm.resp.c_role'), __('pcm.resp.c_dates'), '', '', '', '', ''];
    foreach ($rec['resp'] as $r) {
        $rows[] = [$r['scope_label'], __('pcm.resp.raci.' . strtolower((string)$r['raci'])) . ((int)$r['is_backup'] === 1 ? ' (' . __('pcm.resp.backup') . ')' : ''),
                   trim($d($r['valid_from']) . ' – ' . $d($r['valid_to']), ' –'), '', '', '', '', ''];
    }
    return $rows;
}
