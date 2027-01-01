# REST APIs

**Integrators read `api/REST.md`, not this file.** `api/REST.md` documents:

- the PPR and PPCL v1 gateways: authentication, status codes, permissions, every resource, attachments, webhooks
  and examples;
- the CMMS `/api/v1` procurement resources and currencies.

It ships with the product, together with `api/ppr/v1/openapi.json` and `api/ppcl/v1/openapi.json` (the module manual
pages that also listed the API were retired into the in-app manual). `_audit/verify_api_docs.php` keeps them equal to the code:
every documented route exists, and every route is documented. Change the code and those documents in the same
change.

This file is for developers: where the REST code lives and how it is put together. Authentication is in
[request-lifecycle.md](request-lifecycle.md#6-rest-v1-and-the-module-apis).

## CMMS REST v1: `/api/v1/`

| File | Role |
|---|---|
| `api/v1/.htaccess` | repeats the HTTPS redirect, then rewrites `/api/v1/<path>` to `index.php/<path>` |
| `api/v1/bootstrap.php` | error handler, database, session, RBAC, same-origin CORS, `api_authenticate()`, and the helpers below |
| `api/v1/index.php` | the router: `GET /api/v1/` lists the resources. Each first path segment is routed to `resources/<name>.php` |
| `api/v1/resources/*.php` | one `handle_<name>($method, $id, $input)` per resource |

The resources are `users roles equipment equipment-categories toolings production-lines tickets ticket-actions work-orders inventory
vendors purchase-orders purchase-requests stats audit api-keys ai-context me`. `toolings` has the sub-resources
`/{id}/bom` and `/{id}/documents`. `api-keys` (POST only, `manage_users`) and `me` are handled inside `index.php`.
`ai-context` needs `manage_settings`.

Helpers from `bootstrap.php`:

| Helper | Does |
|---|---|
| `api_response($success, $data, $message, $status, $meta)` | sends `{success, data, message, timestamp, meta?}` and exits |
| `api_error($message, $status = 400)` | the same, with `success: false` |
| `get_json_input()` | the JSON body as an array. An empty body is `[]`, and an invalid one is a 400 |
| `current_api_user()` | the session identity, or 401 |
| `require_api_perm('key')` | 403 without the permission |
| `get_pagination()`, `build_meta()` | `page`, `per_page` (at most 100), and the meta block |

REST writes use the same shared rules as the pages, so the two cannot drift:

- `inc/techident.php` for the name stamped on interventions;
- `inc/ticketid.php` for ticket ids;
- `inc/ticket_guard.php` for one open ticket per machine: `POST /tickets` answers 409 with
  `data: {reason: "open_ticket", open_ticket_ids: [...]}` and a message naming them;
- `inc/user_access.php` for a person's role and exceptions;
- `wcc_issue_api_key()` for keys;
- `wcc_admin_lockout_reason()` for the last administrator.

When a REST route needs a rule a page already has, call that rule's function. Do not re-implement it.

To add a resource:

1. Write `resources/<name>.php` with `handle_<name>()`.
2. Add a `case` to the switch in `index.php`, and the name to the discovery list.
3. Call `require_api_perm()` for every method, answer bad input with `api_error(..., 422)`, and write through the
   shared `inc/` functions.
4. Do not handle CSRF yourself. `bootstrap.php` requires a token for every unsafe method that came in on the browser
   cookie.

The discovery answer's `docs` field names `api/REST.md`. The web server does not serve it (the root `.htaccess` denies
`.md`): it is read in the program folder.

## PPR and PPCL APIs

| Path | Role |
|---|---|
| `api/ppr/*.php`, `api/ppcl/*.php` | the module endpoints, used by the module pages, devices and integrations |
| `api/ppr/db.php`, `api/ppcl/db.php` | each endpoint's bootstrap: `inc/api_fatal.php`, JSON headers, same-origin CORS, then the module core (`inc/ppr_core.php`, `inc/ppcl_core.php`) |
| `ppr_require_perm()`, `ppcl_require_perm()` | authentication and permission in one call. Accepted credentials: the module session token (`X-PPR-Session` / `X-PPCL-Session`), a module API key (`X-API-Key`), a paired device token, or the CMMS session (through the session gate) |
| `api/ppr/v1/index.php`, `api/ppcl/v1/index.php` | the REST gateways; `openapi.json` beside each lists the routes with an `x-permission` per route |
| `api/_rest_kit.php` | the gateway toolkit: the path from `PATH_INFO` or the URI, the method override (`X-HTTP-Method-Override` on POST), the cached JSON body, and `rest_legacy_call()` |

A gateway route does not duplicate the endpoint. `rest_legacy_call()` calls the module endpoint over loopback with
the caller's credentials. It forwards `X-Client-Action-Id` and `X-Client-Made-At`, and names the real client in
`X-WCC-Gateway-Client`. Throttling and loopback-only detail (such as the health endpoint) are judged by the real
client: `wcc_client_ip()` believes that header only from loopback. One endpoint therefore enforces each rule, whether
it is called directly or through `/v1`.

`http_sweep.php` finds pages by walking `*.php` files, so it never requests a rewrite route.
`_audit/verify_rest_routes.php` requests every documented route and fails on any 5xx.
`_audit/verify_ppr_api_parity.php` and `verify_rest_gateway.php` cover the gateways.

## Companion endpoints

The companion app calls `api/companion/*.php` and some of the JSON endpoints in `api/` (take-over, close-out, hold,
comments, notifications ...). They authenticate with `inc/api_guard.php`, which accepts the paired device token
(see [security.md](security.md#paired-devices-incdevicesphp)). Queued actions follow
[offline-entries.md](offline-entries.md).

Every change to what these endpoints accept or answer is a contract change for the app. Such changes are recorded in
`docs/COMPANION_APP_CHANGES.md`, a development document that does not ship.
