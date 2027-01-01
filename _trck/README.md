# Order progress (`_trck/`)

The line of steps that shows how far a purchase order has come. It is a part of other pages, so this folder has no page to open.

## Pages

| Page | What it does | Who may open it |
|---|---|---|
| `tracking_stepper.php` | Draws the steps: submitted, cost approved, shipment sent, in transit, goods received, items registered | Shown on the purchasing pages |

## Good to know

- It is used by `_logi/purchase_orders.php` and `_logi/purchase_requests.php`.
- The button for the next step only appears for people who may take it: approving the cost needs `approve_purchase_orders`, the steps after it need `fulfill_purchase_orders`.
- The names in the last column are permissions. Give them to a role on the Roles page of People & Competence. They are all explained in [docs/dev/permissions.md](../docs/dev/permissions.md).
