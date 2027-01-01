<?php
/**
 * WCC CMMS — ticket identifier generation.
 *
 * `active_tickets.ticket_id` is the primary key, and it used to be built as
 * "TK-WEB-" . date('ymd-His') — second-resolution. Two operators registering a
 * fault in the same second produced the same key and the second INSERT failed
 * outright. On a busy line, with several terminals and a shift change, that is
 * not a theoretical race: it is a hard error on the most-used path in the app.
 *
 * The ID was also accepted from the request body when supplied, so a caller could
 * pick any identifier it liked, including one already in use.
 *
 * Format: TK-YYMMDD-HHMMSS, the moment of the report. When that id is taken, wcc_insert_ticket() takes the next free second.
 */

/** The four priorities a ticket can carry - the register form's choices. Stored as typed (active_tickets.priority
    is varchar): every writer checks against this list, or "urgent" and markup land in the column (2026-10-12). */
const WCC_TICKET_PRIORITIES = ['critical', 'high', 'normal', 'low'];

/** Next free identifier for today (Ticket). Not a reservation — see wcc_insert_ticket(). */
function wcc_next_ticket_id(PDO $pdo, ?string $time = null): string
{
    $time = $time ?: date('ymd-His');
    return 'TK-' . $time;
}

/** Display label for a numeric work_orders.wo_id (INT AUTO_INCREMENT). */
function wcc_wo_label($woId): string
{
    $n = (int)$woId;
    return $n > 0 ? ('WO-' . $n) : 'WO';
}

/**
 * Insert a ticket under a freshly generated id. When another request has this second, the next one is tried at once: until
 * 2027-01-01 this slept a second and gave up after three, so at a shift change people were told "Could not create ticket"
 * (load test with 500 people). The id may so lie a few seconds ahead; the report's own time is stored beside it.
 *
 * @param callable $insert function(string $ticketId): void — performs the INSERT
 * @return string the id actually committed
 * @throws RuntimeException if it cannot settle within the attempt budget
 */
function wcc_insert_ticket(PDO $pdo, callable $insert, int $attempts = 120): string
{
    $now = time();
    for ($i = 0; $i < $attempts; $i++) {
        $id = wcc_next_ticket_id($pdo, date('ymd-His', $now + $i));
        try {
            $insert($id);
            return $id;
        } catch (PDOException $e) {
            /* SQLSTATE 23000 is the WHOLE integrity-constraint class: MySQL 1062 (duplicate
               key) and 1452 (foreign key violation) both raise it, and active_tickets.equip_id
               has an FK to equipment. Treating 23000 as "someone took this second" meant a
               nonexistent equip_id was retried three times - it will not exist next second
               either - and then threw a RuntimeException that neither caller catches: a
               3-second stall answered with an empty HTTP 500. Discriminate on the DRIVER code.
               Measured 2026-09-12; see _audit/verify_ticket_create_errors.php. */
            $driverCode = (int)($e->errorInfo[1] ?? 0);
            if ($driverCode !== 1062) { throw $e; }
            // Someone else has this second: on to the next one, without waiting.
        }
    }
    throw new RuntimeException('Could not allocate a unique ticket ID after ' . $attempts . ' attempts.');
}

/**
 * Insert a work order under a freshly generated id, retrying if another request wins
 * the race for the same timestamp.
 *
 * @param callable $insert function(string $woId): void — performs the INSERT
 * @return string the id actually committed
 * @throws RuntimeException if it cannot settle within the attempt budget
 */
function wcc_insert_wo(PDO $pdo, callable $insert, int $attempts = 3): string
{
    $insert(null);
    $id = (string)$pdo->lastInsertId();
    if ($id === '' || $id === '0') {
        throw new RuntimeException('Work order insert did not produce an id.');
    }
    return $id;
}
