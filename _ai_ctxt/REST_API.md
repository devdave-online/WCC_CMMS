# Talking to WCC from outside

`api/REST.md` is the full reference; this is the way in. All addresses are on the plant's own server.

## Signing in

Make an account for the program in **People & Competence → Agent access** (role System Agent) and give it only the
permissions it needs. Its key is shown once: `WCC-<user id>-<hex>`. Send it with every request:

```http
GET /api/v1/me
X-API-Key: WCC-12-...
```

`/api/v1/` also accepts HTTP Basic and the token of a paired phone. Production Performance and Process Parameters have
keys of their own (made on each module's **Integrations** page), which never hold an administrator's permissions. A
browser's session cookie works too, and then every change needs the CSRF token.

## The answer

`/api/v1/` answers `{success, data, message, timestamp, meta?}`. Lists take `page` and `per_page` (at most 100). 401 = not
signed in, 403 = no permission, 404 = not there, 409 = in conflict with something (an open ticket on that machine), 422 =
the input is not valid.

The module APIs answer `{status, apiVersion, ...}`.

## Maintenance: `/api/v1/<resource>`

| Resource | Read needs | Change needs |
|---|---|---|
| `me` | any account | |
| `tickets` | `view_tickets` | `create_tickets`, `takeover_tickets`, `closeout_tickets` |
| `ticket-actions` | `view_tickets` | `takeover_tickets` |
| `work-orders` | `view_work_orders` | `manage_settings` to make one, `manage_work_orders` to change one |
| `equipment` | `view_equipment` | `manage_equipment` |
| `equipment-categories` | `view_equipment` | |
| `toolings`, with `/{id}/bom` and `/{id}/documents` | `view_toolings` | `manage_toolings` |
| `production-lines` | `view_production_lines` | `manage_production_lines` |
| `inventory` | `view_inventory` | `manage_inventory` |
| `vendors` | `view_vendors` | `manage_vendors` |
| `purchase-requests` | `view_purchase_requests` | `create_purchase_requests` |
| `purchase-orders` | `view_purchase_requests` | see `api/REST.md` |
| `users`, `roles` | `manage_users` | `manage_users` |
| `api-keys` | | `manage_users` |
| `stats` | `view_statistics` | |
| `audit` | `view_history` | |
| `ai-context` | `manage_settings` | |

`GET /api/v1/` lists them. `ai-context` returns this briefing; `?section=KEY_FLOWS` returns one file, `?live=1` adds a few
counts and sample rows from the database.

## The modules

`/api/ppr/v1/` and `/api/ppcl/v1/`, each described by its `openapi.json`. Accounts are not managed there but in People &
Competence.

## The phone app

`api/companion/` and the JSON files in `api/` belong to the companion app. They are not a public API: they follow the app.
