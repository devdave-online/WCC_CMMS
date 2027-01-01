<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
// Set the content type to JSON so the browser knows how to read this
header('Content-Type: application/json');

// Team directory for the ticket pickers - any logged-in user who can open the registration
// flows needs this; keep login gate (not a sensitive ledger).
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_login();

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/people.php';
$pdo = get_wcc_db_connection();

try {
    /*
     * WHO IS IN THIS LIST. Until 2026-09-12 the answer was "whose department starts with the
     * string the client sent", and the only caller sent 'technical' - which matched 0 of 428
     * users, so register.php and _maint/takeover.php rendered an EMPTY picker and ticket
     * registration was impossible in a browser.
     *
     * The audience is now resolved by PERMISSION through inc/people.php. `?audience=` is the
     * way to ask; `?role=technical` still works because the Android companion app sends it
     * (and was getting the same empty list). An unrecognised `?role=` keeps the old
     * department behaviour so nothing else silently changes shape.
     */
    $audience = (string)($_GET['audience'] ?? $_GET['role'] ?? 'ticket.pic');
    $people   = wcc_people_for_audience($pdo, $audience);

    /* ?equip_id=N: mark who is Responsible or Accountable for that machine (People & Competence RACI), so
       the form can offer them first. Same people, same order, two optional fields: {"raci": "R"|"A", "raci_rank": n}
       - the lower the rank, the closer the role is to the machine (its own R first). */
    $equipId = isset($_GET['equip_id']) && ctype_digit((string)$_GET['equip_id']) ? (int)$_GET['equip_id'] : 0;
    if ($equipId > 0 && $people !== null) {
        require_once __DIR__ . '/../inc/pcm_resp.php';
        require_once __DIR__ . '/../inc/pcm_gate.php';
        $rows  = wcc_people_rows_for_audience($pdo, $audience) ?? [];
        $resp  = pcm_resp_for_equipment($pdo, $equipId);
        /* the qualification checks, when switched on: {"gate": "block"|"warn"} marks - nobody is left out */
        $marks = pcm_gate_marks($pdo, array_column($rows, 'user_id'), ['equip_id' => $equipId]);
        if ($resp !== [] || $marks !== []) {
            $people = [];
            foreach ($rows as $u) {
                if (trim((string)$u['full_name']) === '') { continue; }
                $row = ['badge_number' => $u['badge_number'], 'full_name' => $u['full_name']];
                if (isset($resp[$u['user_id']])) { $row['raci'] = $resp[$u['user_id']]['raci']; $row['raci_rank'] = $resp[$u['user_id']]['rank']; }
                if (isset($marks[$u['user_id']])) { $row['gate'] = $marks[$u['user_id']]; }
                $people[] = $row;
            }
        }
    }

    if ($people === null) {
        // legacy department match, for any caller still naming a department
        $stmt = $pdo->prepare("SELECT badge_number, full_name FROM users
                                WHERE status = 'active' AND full_name IS NOT NULL AND full_name != ''
                                  AND department LIKE ?
                                ORDER BY full_name ASC");
        $stmt->execute([$audience . '%']);
        $people = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Shape is unchanged: the companion app's LegacyTeamResponseDto reads {status, data[]}.
    echo json_encode(['status' => 'success', 'data' => $people]);

} catch (PDOException $e) {
    // Log the detail, return a generic message (never leak SQL/internal detail)
    error_log('[WCC get_team] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('api.msg.could_not_load_team_directory')]);
}
