<?php
/**
 * Attribute existing intervention rows to a person: ticket_actions.tech_user_id from tech_name.
 *
 *   php migrations/0048_pcm_experience.php --dry      report what would be set, change nothing
 *   php migrations/0048_pcm_experience.php --apply    set it, then report what is left unmatched
 *   ... --ticket-like=FNTEST-PX-%                     only rows of matching tickets (the verifier's fixtures)
 *
 * Runs AFTER 0048_pcm_experience.sql (which adds the column). The writers stamp tech_name with the
 * badge number, else the username (inc/techident.php wcc_tech_name); imported history carries display
 * names. So a name is matched against badge_number, username and full_name - and used ONLY when exactly
 * one account answers to it. A full name two people share is ambiguous and is left unmatched rather than
 * given to either of them: hours on the wrong person's ladder are worse than hours on nobody's.
 *
 * Unmatched names are REPORTED with their row counts - the first ladder dropped them silently. SAFE TO
 * RE-RUN: only rows whose tech_user_id is still NULL are touched.
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';

$apply = in_array('--apply', $argv, true);
if (!$apply && !in_array('--dry', $argv, true)) {
    exit("usage: php migrations/0048_pcm_experience.php --dry | --apply\n");
}
$like = null;
foreach ($argv as $a) { if (str_starts_with($a, '--ticket-like=')) { $like = substr($a, 14); } }
$scope = $like === null ? '' : ' AND ticket_id LIKE ?';
$pdo = get_wcc_db_connection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/* every spelling -> the accounts that answer to it */
$owners = [];
foreach ($pdo->query('SELECT user_id, badge_number, username, full_name FROM users')->fetchAll(PDO::FETCH_ASSOC) as $u) {
    foreach (['badge_number', 'username', 'full_name'] as $k) {
        $v = mb_strtolower(trim((string)($u[$k] ?? '')));
        if ($v !== '') { $owners[$v][(int)$u['user_id']] = true; }
    }
}

$st = $pdo->prepare('SELECT tech_name, COUNT(*) AS n FROM ticket_actions WHERE tech_user_id IS NULL' . $scope . ' GROUP BY tech_name');
$st->execute($like === null ? [] : [$like]);
$names = $st->fetchAll(PDO::FETCH_ASSOC);
$set = 0; $rowsSet = 0; $unmatched = []; $ambiguous = [];
$upd = $pdo->prepare('UPDATE ticket_actions SET tech_user_id = ? WHERE tech_user_id IS NULL AND tech_name = ?' . $scope);
foreach ($names as $r) {
    $name = (string)$r['tech_name'];
    $key = mb_strtolower(trim($name));
    $ids = array_keys($owners[$key] ?? []);
    if (count($ids) === 1) {
        if ($apply) { $upd->execute($like === null ? [$ids[0], $name] : [$ids[0], $name, $like]); }
        $set++; $rowsSet += (int)$r['n'];
    } elseif (count($ids) > 1) {
        $ambiguous[$name] = (int)$r['n'];
    } else {
        $unmatched[$name] = (int)$r['n'];
    }
}

printf("%s: %d name(s) matched one account (%d row(s))%s\n", $apply ? 'APPLIED' : 'DRY RUN', $set, $rowsSet, $apply ? '' : ' - nothing written');
foreach (['ambiguous - more than one account answers to it' => $ambiguous, 'unmatched - no account answers to it' => $unmatched] as $what => $list) {
    if ($list === []) { continue; }
    arsort($list);
    printf("%d name(s) %s:\n", count($list), $what);
    foreach ($list as $n => $c) { printf("  %-40s %d row(s)\n", $n === '' ? '(empty)' : $n, $c); }
}
$st = $pdo->prepare('SELECT COUNT(*) FROM ticket_actions WHERE tech_user_id IS NULL' . $scope);
$st->execute($like === null ? [] : [$like]);
$left = (int)$st->fetchColumn();
printf("rows still without a person: %d (they count toward nobody's ladder until a name is fixed)\n", $left);
