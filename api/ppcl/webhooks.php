<?php
/**
 * PPCL outbound webhooks.
 * GET list (+ optional deliveries) | POST create | PATCH update | DELETE | POST action=test
 *
 * OP-50 (2026-10-14): POST and PATCH use the Integrations page's checks (inc/module_integrations.php), not copies of
 * them: wcc_mi_webhook_events_check() for the event names - an unknown name answers 422 naming it, an empty list 422,
 * '*' still means every event - and wcc_mi_url_check() for the address - a blocked one answers 422 naming the reason.
 * Until then both stored any events array and any http(s) address. Resuming a paused webhook re-checks its address,
 * as the page does. Rows stored before are left as they are: a PATCH that changes neither the address, the events nor
 * the active flag does not judge them. Changes and deletes are audited (only the creation was).
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/module_integrations.php';

/** The address, if the Integrations page would take it; otherwise 400 (none, or not text) or 422 naming the reason. */
function ppcl_wh_api_url(mixed $url): string
{
    if (!is_string($url) || trim($url) === '') ppcl_err('Valid http(s) url required', 400, ['field' => 'url']);
    $check = wcc_mi_url_check($url);
    if (!$check['ok']) ppcl_err($check['error'], 422, ['field' => 'url', 'reason' => $check['reason']]);
    return trim($url);
}

/** The events, if the Integrations page would take them (normalised: '*' alone); otherwise 400 (not a list) or 422. */
function ppcl_wh_api_events(mixed $events): array
{
    if (!is_array($events)) ppcl_err('events must be a list of event names', 400, ['field' => 'events']);
    $check = wcc_mi_webhook_events_check('ppcl', array_values($events));
    if (!$check['ok']) ppcl_err($check['error'], 422, ['field' => 'events'] + (isset($check['event']) ? ['event' => $check['event']] : []));
    return $check['events'];
}

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    $actor = ppcl_require_perm('ppcl.integrations');
    $in = ppcl_json_input();

    if ($method === 'GET') {
        $rows = $pdo->query('SELECT * FROM module_webhooks WHERE module = \'ppcl\' ORDER BY created_at DESC')->fetchAll();
        $hooks = array_map(function ($r) {
            return [
                'id' => $r['id'],
                'name' => $r['name'],
                'url' => $r['url'],
                'hasSecret' => trim((string)($r['secret'] ?? '')) !== '',
                'events' => ppcl_jdec($r['events_json'], null),
                'active' => !empty($r['active']),
                'createdAt' => $r['created_at'],
                'lastFiredAt' => $r['last_fired_at'],
                'lastStatusCode' => $r['last_status_code'] !== null ? (int)$r['last_status_code'] : null,
                'lastError' => $r['last_error'],
                'createdBy' => $r['created_by'],
            ];
        }, $rows);
        $deliveries = [];
        if (isset($_GET['deliveries'])) {
            $lim = min(100, max(1, (int)($_GET['limit'] ?? 30)));
            $drows = $pdo->query("SELECT * FROM module_webhook_deliveries WHERE module = 'ppcl' ORDER BY created_at DESC LIMIT {$lim}")->fetchAll();
            $deliveries = array_map(function ($d) {
                return [
                    'id' => $d['id'],
                    'webhookId' => $d['webhook_id'],
                    'event' => $d['event'],
                    'success' => !empty($d['success']),
                    'statusCode' => $d['status_code'] !== null ? (int)$d['status_code'] : null,
                    'responseSnippet' => $d['response_snippet'],
                    'createdAt' => $d['created_at'],
                ];
            }, $drows);
        }
        ppcl_ok([
            'webhooks' => $hooks,
            'count' => count($hooks),
            'eventCatalog' => ppcl_webhook_event_catalog(),
            'deliveries' => $deliveries,
        ]);
    }

    if ($method === 'POST') {
        $action = (string)($in['action'] ?? 'create');
        if ($action === 'test') {
            $result = ppcl_dispatch_webhooks($pdo, 'test.ping', [
                'message' => 'PPCL webhook test from ' . ($actor['username'] ?? 'master'),
                'testedBy' => $actor['username'] ?? null,
            ]);
            ppcl_ok(['message' => 'Test event dispatched', 'result' => $result]);
        }
        $name = trim((string)($in['name'] ?? 'Webhook'));
        $url = ppcl_wh_api_url($in['url'] ?? '');
        /* omitted: every event, as before; sent: the page's rule (an empty list is refused) */
        $events = ppcl_wh_api_events(array_key_exists('events', $in) && $in['events'] !== null ? $in['events'] : ['*']);
        /* optional, default true: a webhook can be created paused, checked like any other */
        $active = array_key_exists('active', $in) ? (!empty($in['active']) ? 1 : 0) : 1;
        $id = ppcl_uid('wh');
        $secret = trim((string)($in['secret'] ?? ''));
        $pdo->prepare('INSERT INTO module_webhooks (module, id, name, url, secret, events_json, active, created_at, created_by)
            VALUES (\'ppcl\', ?,?,?,?,?,?,?,?)')->execute([
            $id, $name, $url, $secret !== '' ? $secret : null,
            ppcl_jenc($events), $active, date('c'), $actor['id'] ?? null,
        ]);
        ppcl_audit_log($pdo, [
            'action' => 'webhook.create',
            'entityType' => 'webhook',
            'entityId' => $id,
            'entityLabel' => $name,
            'summary' => ($actor['username'] ?? 'user') . " created webhook {$name}",
            'userId' => $actor['id'] ?? null,
            'username' => $actor['username'] ?? null,
            'displayName' => $actor['displayName'] ?? null,
            'meta' => ['url' => $url, 'events' => $events, 'active' => $active === 1, 'via' => 'api'],
        ]);
        ppcl_ok(['webhook' => ['id' => $id, 'name' => $name, 'url' => $url, 'events' => $events, 'active' => $active === 1]], 201);
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $id = (string)($in['id'] ?? $_GET['id'] ?? '');
        if ($id === '') ppcl_err('id required');
        $stmt = $pdo->prepare('SELECT * FROM module_webhooks WHERE module = \'ppcl\' AND id = ?');
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        if (!$r) ppcl_err('Webhook not found', 404);
        $urlSent = array_key_exists('url', $in) && $in['url'] !== null;
        $name = array_key_exists('name', $in) ? trim((string)$in['name']) : (string)$r['name'];
        $url = $urlSent ? ppcl_wh_api_url($in['url']) : (string)$r['url'];
        $active = array_key_exists('active', $in) ? (!empty($in['active']) ? 1 : 0) : (int)$r['active'];
        /* resuming re-checks the stored address, as the Integrations page does (a new one was checked just above) */
        if ($active === 1 && (int)$r['active'] !== 1 && !$urlSent) {
            ppcl_wh_api_url($url);
        }
        $secret = $r['secret'];
        if (array_key_exists('secret', $in)) {
            $s = trim((string)$in['secret']);
            $secret = $s === '' ? null : $s;
        }
        $eventsJson = $r['events_json'];
        if (array_key_exists('events', $in) && $in['events'] !== null) {
            $eventsJson = ppcl_jenc(ppcl_wh_api_events($in['events']));
        }
        $changed = [];
        if ($name !== (string)$r['name']) $changed['name'] = ['from' => $r['name'], 'to' => $name];
        if ($url !== (string)$r['url']) $changed['url'] = ['from' => $r['url'], 'to' => $url];
        if ($active !== (int)$r['active']) $changed['active'] = ['from' => (int)$r['active'] === 1, 'to' => $active === 1];
        if ($eventsJson !== $r['events_json']) $changed['events'] = ['from' => ppcl_jdec($r['events_json'], null), 'to' => ppcl_jdec($eventsJson, null)];
        if ($secret !== $r['secret']) $changed['secret'] = $secret === null ? 'removed' : 'set';
        $pdo->prepare('UPDATE module_webhooks SET name=?, url=?, secret=?, events_json=?, active=? WHERE module = \'ppcl\' AND id=?')
            ->execute([$name, $url, $secret, $eventsJson, $active, $id]);
        if ($changed !== []) {
            ppcl_audit_log($pdo, [
                'action' => 'webhook.update',
                'entityType' => 'webhook',
                'entityId' => $id,
                'entityLabel' => $name,
                'summary' => ($actor['username'] ?? 'user') . " changed webhook {$name}",
                'userId' => $actor['id'] ?? null,
                'username' => $actor['username'] ?? null,
                'displayName' => $actor['displayName'] ?? null,
                'meta' => $changed + ['via' => 'api'],
            ]);
        }
        ppcl_ok(['message' => 'Webhook updated', 'webhook' => ['id' => $id, 'name' => $name, 'url' => $url,
            'events' => ppcl_jdec($eventsJson, null), 'active' => $active === 1]]);
    }

    if ($method === 'DELETE') {
        $id = (string)($in['id'] ?? $_GET['id'] ?? '');
        if ($id === '') ppcl_err('id required');
        $stmt = $pdo->prepare('SELECT name, url FROM module_webhooks WHERE module = \'ppcl\' AND id = ?');
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        $pdo->prepare('DELETE FROM module_webhook_deliveries WHERE module = \'ppcl\' AND webhook_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM module_webhooks WHERE module = \'ppcl\' AND id = ?')->execute([$id]);
        if ($r) {
            ppcl_audit_log($pdo, [
                'action' => 'webhook.delete',
                'entityType' => 'webhook',
                'entityId' => $id,
                'entityLabel' => $r['name'],
                'summary' => ($actor['username'] ?? 'user') . " deleted webhook {$r['name']}",
                'userId' => $actor['id'] ?? null,
                'username' => $actor['username'] ?? null,
                'displayName' => $actor['displayName'] ?? null,
                'meta' => ['url' => $r['url'], 'via' => 'api'],
            ]);
        }
        ppcl_ok(['message' => 'Webhook deleted']);
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}
