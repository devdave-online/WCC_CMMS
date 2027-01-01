<?php
/**
 * People & Competence (PCM) - the module's page registry.
 *
 * DTMS reworked (David, 2026-10-01): accounts, roles, skills, certifications, training documents
 * and a responsibility matrix in one module, with the CMMS look. The sidebar (_pcm/nav_sections.php)
 * and the landing tiles (_pcm/index.php) read this ONE list, so a page is linked from both places or
 * from neither.
 *
 * A page is linked only once its file exists. The module is built in phases, and while a PCM page is
 * not there yet its entry may name a `fallback` - the page that does the job today (user management
 * is _mgmt/users.php until it moves). No entry ever points at a page that is not on disk.
 */

require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/i18n.php';

/**
 * @return list<array{section:string,key:string,href:string,icon:string,any_of:list<string>,fallback?:string}>
 *   any_of: the entry is shown to holders of ANY of these permissions; 'pcm:trainer' = a trainer (level 4)
 *   on at least one active skill - they qualify people on it without holding an assessor permission
 *   fallback_any_of: who may open the FALLBACK page (defaults to any_of). A supervisor may see People
 *   once it is a PCM page (pcm.people.view), but _mgmt/users.php demands manage_users - linking it
 *   to them would be a dead end.
 */
function pcm_pages(): array
{
    return [
        ['section' => 'overview',         'key' => 'overview',         'href' => '/_pcm/index.php',            'icon' => '🎓', 'any_of' => ['pcm.view']],
        ['section' => 'overview',         'key' => 'my_record',        'href' => '/_pcm/person.php',           'icon' => '🪪', 'any_of' => ['pcm.view']],
        ['section' => 'people',           'key' => 'people',           'href' => '/_pcm/people.php',           'icon' => '👥', 'any_of' => ['manage_users']],   /* account management; profiles for pcm.people.view come with the matrix */
        ['section' => 'people',           'key' => 'roles',            'href' => '/_pcm/roles.php',            'icon' => '🔐', 'any_of' => ['manage_users']],
        ['section' => 'people',           'key' => 'pto_requests',     'href' => '/_pcm/pto_requests.php',     'icon' => '🏖️', 'any_of' => ['manage_pto']],   /* time-off requests to decide (DR-07 A14) */
        /* OP-86 phase C (2026-10-20): moved from the CMMS with their gates unchanged - they apply to every module's sign-in */
        ['section' => 'people',           'key' => 'security',         'href' => '/_pcm/security.php',         'icon' => '👁️', 'any_of' => ['manage_settings']],
        ['section' => 'people',           'key' => 'agent_access',     'href' => '/_pcm/agent_access.php',     'icon' => '🤖', 'any_of' => ['manage_settings']],
        ['section' => 'competence',       'key' => 'matrix',           'href' => '/_pcm/matrix.php',           'icon' => '🧩', 'any_of' => ['pcm.people.view', 'pcm.skills.assess', 'pcm:trainer']],
        ['section' => 'competence',       'key' => 'skills',           'href' => '/_pcm/skills.php',           'icon' => '📚', 'any_of' => ['pcm.skills.manage']],
        ['section' => 'competence',       'key' => 'coverage',         'href' => '/_pcm/coverage.php',         'icon' => '🛡️', 'any_of' => ['pcm.people.view']],
        ['section' => 'competence',       'key' => 'gate',             'href' => '/_pcm/gate.php',             'icon' => '🚦', 'any_of' => ['pcm.gate.override', 'pcm.manage']],
        ['section' => 'competence',       'key' => 'ladder',           'href' => '/_pcm/ladder.php',           'icon' => '🏆', 'any_of' => ['pcm.view']],
        ['section' => 'certifications',   'key' => 'credentials',      'href' => '/_pcm/credentials.php',      'icon' => '📜', 'any_of' => ['pcm.view']],
        ['section' => 'certifications',   'key' => 'credential_types', 'href' => '/_pcm/credential_types.php', 'icon' => '🏷️', 'any_of' => ['pcm.certs.manage']],
        ['section' => 'certifications',   'key' => 'approvals',        'href' => '/_pcm/approvals.php',        'icon' => '✅', 'any_of' => ['pcm.certs.approve']],
        ['section' => 'training',         'key' => 'my_training',      'href' => '/_pcm/my_training.php',      'icon' => '✍️', 'any_of' => ['pcm.view']],
        ['section' => 'training',         'key' => 'documents',        'href' => '/_pcm/documents.php',        'icon' => '📑', 'any_of' => ['pcm.docs.author', 'pcm.docs.approve']],
        ['section' => 'training',         'key' => 'records',          'href' => '/_pcm/records.php',          'icon' => '🗄️', 'any_of' => ['pcm.docs.approve']],
        ['section' => 'responsibilities', 'key' => 'raci',             'href' => '/_pcm/responsibilities.php', 'icon' => '🧭', 'any_of' => ['pcm.people.view', 'pcm.resp.manage']],
        ['section' => 'settings',         'key' => 'admin_panel',      'href' => '/_pcm/admin.php',            'icon' => '🧭', 'any_of' => ['pcm.manage']],
        ['section' => 'settings',         'key' => 'settings',       'href' => '/_pcm/settings.php',         'icon' => '⚙️', 'any_of' => ['pcm.manage']],
    ];
}

/** Sections in display order; each is a lang key pcm.section.<name>. */
const PCM_SECTIONS = ['overview', 'people', 'competence', 'certifications', 'training', 'responsibilities', 'settings'];

/**
 * The entries this user may open, each with the href that actually exists ('href' is replaced by the
 * fallback while the PCM page is not on disk; an entry with neither is dropped).
 * @return list<array{section:string,key:string,href:string,icon:string,any_of:list<string>}>
 */
function pcm_visible_pages(): array
{
    $root = dirname(__DIR__);
    $out = [];
    foreach (pcm_pages() as $p) {
        $allowed = false;
        foreach ($p['any_of'] as $perm) {
            if ($perm === 'pcm:trainer' ? pcm_is_trainer() : can($perm)) { $allowed = true; break; }
        }
        if (!$allowed) { continue; }
        if (!is_file($root . $p['href'])) {
            if (empty($p['fallback']) || !is_file($root . $p['fallback'])) { continue; }
            $mayFallback = false;
            foreach ($p['fallback_any_of'] ?? $p['any_of'] as $perm) {
                if (can($perm)) { $mayFallback = true; break; }
            }
            if (!$mayFallback) { continue; }
            $p['href'] = $p['fallback'];
        }
        $out[] = $p;
    }
    return $out;
}

/**
 * Is the signed-in user a trainer (level 4) on at least one active skill? Trainers qualify others on
 * their skills without an assessor permission, so they need the matrix. Asked once per request.
 */
function pcm_is_trainer(): bool
{
    static $is = null;
    if ($is !== null) { return $is; }
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($uid <= 0) { return $is = false; }
    try {
        require_once __DIR__ . '/db.php';
        $st = get_wcc_db_connection()->prepare('SELECT 1 FROM pcm_person_skills ps JOIN pcm_skills s ON s.skill_id = ps.skill_id AND s.active = 1
                                                 WHERE ps.user_id = ? AND ps.level = 4 LIMIT 1');
        $st->execute([$uid]);
        $is = (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('[PCM] trainer check: ' . $e->getMessage());
        $is = false;
    }
    return $is;
}

/** Is this entry the page being served? (the fallback counts: /_mgmt/users.php lights up "People") */
function pcm_page_is_current(array $p): bool
{
    $self = (string)($_SERVER['PHP_SELF'] ?? '');
    return $self === $p['href'];
}
