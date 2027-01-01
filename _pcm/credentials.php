<?php
/**
 * People & Competence - credentials (certificates, licences, authorisations).
 *
 *   /_pcm/credentials.php                   your own, and the form to add or renew one
 *   /_pcm/credentials.php?view=register     everyone's (pcm.people.view, pcm.certs.approve or manage_users)
 *   /_pcm/credentials.php?person=N          one person's - yours, or anyone's under the register rule
 *
 * Every rule is in inc/pcm_credentials.php (who may record, approve, revoke; what counts; the evidence
 * checks). This page decides what to offer and passes the request on.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_skills.php';
require_once __DIR__ . '/../inc/pcm_credentials.php';
require_once __DIR__ . '/../inc/pagination.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$canRegister = can('pcm.people.view') || can('pcm.certs.approve') || can('manage_users');
$isApprover  = can('pcm.certs.approve');
$person = isset($_GET['person']) && ctype_digit((string)$_GET['person']) ? (int)$_GET['person'] : 0;
if ($person > 0 && $person !== $self && !$canRegister) {
    require_perm('pcm.people.view');   /* the standard 403: someone else's credentials need the register rule */
}
$register = $canRegister && (($_GET['view'] ?? '') === 'register' || ($person > 0 && $person !== $self));
$here = '/_pcm/credentials.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    /* a body over post_max_size arrives EMPTY - no token, no file - so say what happened instead of a token error */
    if ($_POST === [] && $_FILES === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $_SESSION['pcm_notice'] = ['err', __('pcm.cred.err_too_big', ['mb' => pcm_cred_max_mb($pdo)])];
        header('Location: /_pcm/credentials.php');
        exit;
    }
    wcc_csrf_require($_POST['csrf'] ?? null);
    $back = (string)($_POST['back'] ?? '');
    if (!preg_match('#^/_pcm/credentials\.php(\?[A-Za-z0-9_=&%.\-]*)?$#', $back)) { $back = '/_pcm/credentials.php'; }
    $perms = pcm_perms_of($pdo, $self);
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'submit') {
        $for = $self;
        $forName = trim((string)($_POST['for_user'] ?? ''));
        if ($forName !== '' && $isApprover) {
            $st = $pdo->prepare("SELECT user_id FROM users WHERE username = ? AND status = 'active'");
            $st->execute([$forName]);
            $for = (int)$st->fetchColumn();
        }
        $ev = pcm_evidence_accept($pdo, $_FILES['evidence'] ?? null);
        if (!$ev['ok']) {
            $r = ['ok' => false, 'error' => (string)$ev['error']];
        } elseif ($for <= 0) {
            $r = ['ok' => false, 'error' => __('pcm.cred.err_person')];
        } else {
            $r = pcm_cred_submit($pdo, $self, $perms, [
                'user_id' => $for, 'type_id' => (int)($_POST['type_id'] ?? 0), 'issued_on' => (string)($_POST['issued_on'] ?? ''),
                'expires_on' => (string)($_POST['expires_on'] ?? ''), 'reference' => (string)($_POST['reference'] ?? ''),
                'issuer' => (string)($_POST['issuer'] ?? ''), 'renew_of' => (int)($_POST['renew_of'] ?? 0),
            ], $ev['meta']);
        }
        if (!$r['ok']) {
            if (!empty($ev['meta']['file'])) { @unlink(PCM_EVIDENCE_DIR . '/' . $ev['meta']['file']); }   /* nothing kept for a refused record */
            $_SESSION['pcm_notice'] = ['err', (string)$r['error']];
            $_SESSION['pcm_form'] = array_intersect_key($_POST, array_flip(['type_id', 'issued_on', 'expires_on', 'reference', 'issuer', 'renew_of', 'for_user']));
        } else {
            $_SESSION['pcm_notice'] = ['ok', __($r['status'] === 'pending' ? 'pcm.cred.saved_pending' : 'pcm.cred.saved_active')];
        }
    } elseif ($action === 'revoke') {
        $r = pcm_cred_revoke($pdo, $self, $perms, (int)($_POST['credential_id'] ?? 0), (string)($_POST['reason'] ?? ''));
        $_SESSION['pcm_notice'] = $r['ok'] ? ['ok', __('pcm.cred.revoked')] : ['err', (string)$r['error']];
    }
    header('Location: ' . $back);
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
$form   = $_SESSION['pcm_form'] ?? [];
unset($_SESSION['pcm_notice'], $_SESSION['pcm_form']);

pcm_cred_sweep_if_due($pdo);
$types = pcm_cred_types($pdo);
$lead  = pcm_cred_lead_days($pdo);
$today = date('Y-m-d');
$soon  = (new DateTime($today))->modify('+' . max($lead) . ' days')->format('Y-m-d');

$base = "SELECT c.*, t.name AS type_name, t.code AS type_code, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS holder
           FROM pcm_credentials c JOIN pcm_credential_types t ON t.type_id = c.type_id JOIN users u ON u.user_id = c.user_id";

/* ---- the register: everyone's, filtered */
$rows = []; $total = 0; $pg = null;
$state = (string)($_GET['state'] ?? 'current');
$typeF = (int)($_GET['type'] ?? 0);
if ($register) {
    $pg = wcc_page_params(50);
    $where = []; $args = [];
    if ($person > 0) { $where[] = 'c.user_id = ?'; $args[] = $person; }
    if ($typeF > 0) { $where[] = 'c.type_id = ?'; $args[] = $typeF; }
    $states = [
        'current'  => "c.status IN ('active','pending')",
        'valid'    => "c.status = 'active' AND (c.expires_on IS NULL OR c.expires_on > ?)",
        'expiring' => "c.status = 'active' AND c.expires_on BETWEEN ? AND ?",
        'expired'  => "c.status = 'active' AND c.expires_on < ?",
        'pending' => "c.status = 'pending'", 'rejected' => "c.status = 'rejected'", 'revoked' => "c.status = 'revoked'",
        'superseded' => "c.status = 'superseded'", 'all' => '1 = 1',
    ];
    if (!isset($states[$state])) { $state = 'current'; }
    $where[] = $states[$state];
    if ($state === 'valid') { $args[] = $soon; }
    if ($state === 'expiring') { $args[] = $today; $args[] = $soon; }
    if ($state === 'expired') { $args[] = $today; }
    if ($pg['q'] !== '') {
        $where[] = '(u.full_name LIKE ? OR u.username LIKE ? OR u.badge_number LIKE ? OR c.reference LIKE ?)';
        $like = '%' . addcslashes($pg['q'], '%_\\') . '%';
        array_push($args, $like, $like, $like, $like);
    }
    $w = ' WHERE ' . implode(' AND ', $where);
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM pcm_credentials c JOIN users u ON u.user_id = c.user_id$w");
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();
    $st = $pdo->prepare($base . $w . ' ORDER BY (c.expires_on IS NULL), c.expires_on, holder' . wcc_limit_clause($pg));
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
}

/* ---- mine: every record, current first */
$mine = [];
if (!$register) {
    $st = $pdo->prepare($base . " WHERE c.user_id = ? ORDER BY FIELD(c.status, 'pending', 'active', 'rejected', 'revoked', 'superseded'), t.name, c.issued_on DESC");
    $st->execute([$self]);
    $mine = $st->fetchAll(PDO::FETCH_ASSOC);
}
$renew = null;
if (!$register && isset($_GET['renew']) && ctype_digit((string)$_GET['renew'])) {
    $renew = pcm_cred_get($pdo, (int)$_GET['renew']);
    if (!$renew || (int)$renew['user_id'] !== $self || $renew['status'] !== 'active') { $renew = null; }
}
$f = $form + ['type_id' => $renew['type_id'] ?? 0, 'issued_on' => $today, 'expires_on' => '', 'reference' => '', 'issuer' => '',
              'renew_of' => $renew['credential_id'] ?? 0, 'for_user' => ''];
$people = [];
if ($isApprover && !$register) {
    $people = $pdo->query("SELECT username, COALESCE(NULLIF(TRIM(full_name), ''), username) AS name FROM users WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
}
$personName = '';
if ($person > 0) {
    $st = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(full_name), ''), username) FROM users WHERE user_id = ?");
    $st->execute([$person]);
    $personName = (string)$st->fetchColumn();
}

$page_title = $register ? ($person > 0 ? __('pcm.cred.of_person', ['name' => $personName]) : __('pcm.cred.register')) : __('pcm.page.credentials');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';

$fmt = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '—';
$evidenceLink = static function (array $c): string {
    if (empty($c['evidence_file'])) { return '—'; }
    return '<a href="/_pcm/evidence.php?id=' . (int)$c['credential_id'] . '" target="_blank" rel="noopener">' . __e('pcm.cred.view_evidence') . '</a>';
};
$v = static fn(string $k): string => htmlspecialchars((string)($f[$k] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= htmlspecialchars($page_title) ?></h1>
            <p><?= __e($register ? 'pcm.cred.register_intro' : 'pcm.cred.intro') ?></p>
        </div>
        <?php if ($canRegister): ?>
            <div class="pcm-row-actions">
                <a class="pill-btn<?= $register ? '' : ' pill-info' ?>" href="/_pcm/credentials.php"><?= __e('pcm.cred.mine') ?></a>
                <a class="pill-btn<?= $register ? ' pill-info' : '' ?>" href="/_pcm/credentials.php?view=register"><?= __e('pcm.cred.register') ?></a>
                <?php if ($register && can('pcm.people.view')): ?><a class="pill-btn" href="/_pcm/export.php?what=certs">⬇ <?= __e('pcm.export.download') ?></a><?php endif; ?>
            </div>
        <?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

<?php if (!$register): ?>
    <section class="pcm-panel" aria-labelledby="pcmCredMine">
        <h2 id="pcmCredMine"><?= __e('pcm.cred.mine') ?></h2>
        <?php if ($mine === []): ?>
            <p class="pcm-empty"><?= __e('pcm.cred.none_mine') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('pcm.cred.c_credential') ?></th>
                    <th><?= __e('pcm.cred.c_issued') ?></th>
                    <th><?= __e('pcm.cred.c_expires') ?></th>
                    <th><?= __e('pcm.cred.c_state') ?></th>
                    <th><?= __e('pcm.cred.c_evidence') ?></th>
                    <th><?= __e('pcm.cred.c_actions') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($mine as $c): $s = pcm_cred_state($c, $lead, $today); ?>
                    <tr<?= in_array($c['status'], ['superseded', 'rejected', 'revoked'], true) ? ' class="is-inactive"' : '' ?>>
                        <td data-label="<?= __e('pcm.cred.c_credential') ?>"><strong><?= htmlspecialchars((string)$c['type_name']) ?></strong>
                            <?php if ($c['reference'] || $c['issuer']): ?><br><span class="pcm-empty"><?= htmlspecialchars(trim(($c['reference'] ?? '') . ($c['reference'] && $c['issuer'] ? ' · ' : '') . ($c['issuer'] ?? ''))) ?></span><?php endif; ?></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.cred.c_issued') ?>"><?= htmlspecialchars($fmt($c['issued_on'])) ?></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.cred.c_expires') ?>"><?= $c['expires_on'] ? htmlspecialchars($fmt($c['expires_on'])) : __e('pcm.cred.no_expiry') ?></td>
                        <td data-label="<?= __e('pcm.cred.c_state') ?>"><?= pcm_cred_chip($s) ?>
                            <?php if ($c['status'] === 'rejected' && $c['decision_note']): ?><br><span class="pcm-empty"><?= htmlspecialchars((string)$c['decision_note']) ?></span><?php endif; ?>
                            <?php if ($c['status'] === 'revoked'): ?><br><span class="pcm-empty"><?= htmlspecialchars((string)$c['revoke_reason']) ?></span><?php endif; ?></td>
                        <td data-label="<?= __e('pcm.cred.c_evidence') ?>"><?= $evidenceLink($c) ?></td>
                        <td data-label="<?= __e('pcm.cred.c_actions') ?>"><?php if ($c['status'] === 'active'): ?><a class="pill-btn pill-sm" href="/_pcm/credentials.php?renew=<?= (int)$c['credential_id'] ?>#pcmCredForm"><?= __e('pcm.cred.renew') ?></a><?php else: ?>—<?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmCredForm">
        <h2 id="pcmCredForm"><?= __e($renew ? 'pcm.cred.renew_title' : 'pcm.cred.add_title') ?></h2>
        <?php if ($types === []): ?>
            <p class="pcm-empty"><?= __e('pcm.cred.no_types') ?></p>
        <?php else: ?>
        <form method="POST" action="/_pcm/credentials.php" enctype="multipart/form-data" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="submit">
            <input type="hidden" name="back" value="/_pcm/credentials.php">
            <input type="hidden" name="renew_of" value="<?= (int)$f['renew_of'] ?>">
            <input type="hidden" name="MAX_FILE_SIZE" value="<?= pcm_cred_max_mb($pdo) * 1024 * 1024 ?>">
            <?php if ($renew): ?>
                <p class="hint full"><?= __e('pcm.cred.renew_hint', ['type' => (string)$renew['type_name'], 'date' => $fmt($renew['expires_on'])]) ?></p>
                <input type="hidden" name="type_id" value="<?= (int)$renew['type_id'] ?>">
            <?php else: ?>
            <label><?= __e('pcm.cred.f_type') ?>
                <select name="type_id" required data-cn="<?= WCC_CN ?>" data-on-change="pcmCredType(this.value)">
                    <option value=""><?= __e('pcm.skills.f_choose') ?></option>
                    <?php foreach ($types as $tid => $t): ?>
                        <option value="<?= (int)$tid ?>"<?= (int)$f['type_id'] === (int)$tid ? ' selected' : '' ?>><?= htmlspecialchars((string)$t['name']) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <?php if ($isApprover && !$renew): ?>
            <label><?= __e('pcm.cred.f_for') ?>
                <input type="text" name="for_user" list="pcmCredPeople" maxlength="50" value="<?= $v('for_user') ?>" placeholder="<?= __e('pcm.cred.f_for_ph') ?>">
                <datalist id="pcmCredPeople"><?php foreach ($people as $p): ?><option value="<?= htmlspecialchars((string)$p['username'], ENT_QUOTES, 'UTF-8') ?>" label="<?= htmlspecialchars((string)$p['name'], ENT_QUOTES, 'UTF-8') ?>"><?php endforeach; ?></datalist>
                <span class="hint"><?= __e('pcm.cred.f_for_hint') ?></span></label>
            <?php endif; ?>
            <?php foreach ($types as $tid => $t): ?>
                <p class="hint full pcm-type-hint" data-type="<?= (int)$tid ?>"<?= (int)$f['type_id'] === (int)$tid || ($renew && (int)$renew['type_id'] === (int)$tid) ? '' : ' hidden' ?>>
                    <?= $t['validity_months'] !== null ? htmlspecialchars(__n('pcm.cred.hint_validity', (int)$t['validity_months'])) : __e('pcm.cred.hint_no_expiry') ?>
                    · <?= __e((int)$t['evidence_required'] === 1 ? 'pcm.cred.hint_evidence' : 'pcm.cred.hint_no_evidence') ?>
                    · <?= __e((int)$t['approval_required'] === 1 ? 'pcm.cred.hint_approval' : 'pcm.cred.hint_no_approval') ?></p>
            <?php endforeach; ?>
            <label><?= __e('pcm.cred.f_issued') ?>
                <input type="date" name="issued_on" required max="<?= $today ?>" value="<?= $v('issued_on') ?>"></label>
            <label><?= __e('pcm.cred.f_expires') ?>
                <input type="date" name="expires_on" value="<?= $v('expires_on') ?>">
                <span class="hint"><?= __e('pcm.cred.f_expires_hint') ?></span></label>
            <label><?= __e('pcm.cred.f_reference') ?>
                <input type="text" name="reference" maxlength="100" value="<?= $v('reference') ?>"></label>
            <label><?= __e('pcm.cred.f_issuer') ?>
                <input type="text" name="issuer" maxlength="150" value="<?= $v('issuer') ?>"></label>
            <label class="full"><?= __e('pcm.cred.f_evidence') ?>
                <input type="file" name="evidence" accept="application/pdf,image/jpeg,image/png,image/webp">
                <span class="hint"><?= __e('pcm.cred.f_evidence_hint', ['mb' => pcm_cred_max_mb($pdo)]) ?></span></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e($renew ? 'pcm.cred.save_renewal' : 'pcm.cred.save') ?></button>
                <?php if ($renew): ?><a class="pill-btn" href="/_pcm/credentials.php"><?= __e('btn.cancel') ?></a><?php endif; ?>
            </div>
        </form>
        <?php endif; ?>
    </section>

<?php else: ?>
    <form method="GET" action="/_pcm/credentials.php" class="pcm-toolbar">
        <input type="hidden" name="view" value="register">
        <?php if ($person > 0): ?><input type="hidden" name="person" value="<?= $person ?>"><?php endif; ?>
        <input type="search" name="q" value="<?= htmlspecialchars((string)$pg['q'], ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= __e('pcm.cred.search') ?>" aria-label="<?= __e('pcm.cred.search') ?>">
        <select name="type" aria-label="<?= __e('pcm.cred.f_type') ?>">
            <option value="0"><?= __e('pcm.cred.all_types') ?></option>
            <?php foreach (pcm_cred_types($pdo, true) as $tid => $t): ?><option value="<?= (int)$tid ?>"<?= $typeF === (int)$tid ? ' selected' : '' ?>><?= htmlspecialchars((string)$t['name']) ?></option><?php endforeach; ?>
        </select>
        <select name="state" aria-label="<?= __e('pcm.cred.c_state') ?>">
            <?php foreach (['current', 'valid', 'expiring', 'expired', 'pending', 'rejected', 'revoked', 'superseded', 'all'] as $sv): ?>
                <option value="<?= $sv ?>"<?= $state === $sv ? ' selected' : '' ?>><?= __e('pcm.cred.f_state.' . $sv) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="pill-btn pill-info"><?= __e('pcm.matrix.apply') ?></button>
    </form>

    <section class="pcm-panel" aria-labelledby="pcmCredRegister">
        <h2 id="pcmCredRegister"><?= __e('pcm.cred.register') ?> <span class="pcm-chip"><?= $total ?></span></h2>
        <?php if ($rows === []): ?>
            <p class="pcm-empty"><?= __e('pcm.cred.none_found') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('pcm.ladder.person') ?></th>
                    <th><?= __e('pcm.cred.c_credential') ?></th>
                    <th><?= __e('pcm.cred.c_issued') ?></th>
                    <th><?= __e('pcm.cred.c_expires') ?></th>
                    <th><?= __e('pcm.cred.c_state') ?></th>
                    <th><?= __e('pcm.cred.c_evidence') ?></th>
                    <?php if ($isApprover): ?><th><?= __e('pcm.cred.c_actions') ?></th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $c): $s = pcm_cred_state($c, $lead, $today); ?>
                    <tr<?= in_array($c['status'], ['superseded', 'rejected', 'revoked'], true) ? ' class="is-inactive"' : '' ?>>
                        <td><a href="/_pcm/person.php?id=<?= (int)$c['user_id'] ?>"><?= htmlspecialchars((string)$c['holder']) ?></a></td>
                        <td data-label="<?= __e('pcm.cred.c_credential') ?>"><strong><?= htmlspecialchars((string)$c['type_name']) ?></strong>
                            <?php if ($c['reference']): ?><br><span class="pcm-empty"><?= htmlspecialchars((string)$c['reference']) ?></span><?php endif; ?></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.cred.c_issued') ?>"><?= htmlspecialchars($fmt($c['issued_on'])) ?></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.cred.c_expires') ?>"><?= $c['expires_on'] ? htmlspecialchars($fmt($c['expires_on'])) : __e('pcm.cred.no_expiry') ?></td>
                        <td data-label="<?= __e('pcm.cred.c_state') ?>"><?= pcm_cred_chip($s) ?>
                            <?php if ($c['status'] === 'revoked'): ?><br><span class="pcm-empty"><?= htmlspecialchars((string)$c['revoke_reason']) ?></span><?php endif; ?></td>
                        <td data-label="<?= __e('pcm.cred.c_evidence') ?>"><?= $evidenceLink($c) ?></td>
                        <?php if ($isApprover): ?>
                        <td data-label="<?= __e('pcm.cred.c_actions') ?>"><?php if ($c['status'] === 'active' && (int)$c['user_id'] !== $self): ?>
                            <form method="POST" action="/_pcm/credentials.php" class="pcm-revoke">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="revoke">
                                <input type="hidden" name="back" value="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="credential_id" value="<?= (int)$c['credential_id'] ?>">
                                <input type="text" name="reason" required maxlength="255" placeholder="<?= __e('pcm.cred.reason_ph') ?>" aria-label="<?= __e('pcm.cred.reason_ph') ?>">
                                <button type="submit" class="pill-btn pill-sm pill-danger"><?= __e('pcm.cred.revoke') ?></button>
                            </form>
                            <?php else: ?>—<?php endif; ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= wcc_pager_html($pg, $total, 'credentials') ?>
        <?php endif; ?>
    </section>
<?php endif; ?>
</main>
<script nonce="<?= WCC_CN ?>">
/* what the chosen type asks for: validity, evidence, approval - one line per type, the chosen one shown */
function pcmCredType(id) {
    document.querySelectorAll('.pcm-type-hint').forEach(function (el) { el.hidden = el.getAttribute('data-type') !== String(id); });
}
</script>
</body>
</html>
