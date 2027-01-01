# Spare parts and purchasing (`_logi/`)

From the shelf to the supplier and back: what is in stock, who asked for what, what was ordered, what it cost and when it arrived.

## Pages

| Page | What it does | Who may open it |
|---|---|---|
| `inventory.php` | Spare parts with stock, minimum and status | `view_inventory` |
| `inventory_audit.php` | Every stock movement: who, when and why | `view_inventory` |
| `setup_vault_parts.php` | Register and edit spare parts | `manage_inventory` |
| `purchase_requests.php` | Purchase requests: ask for parts and follow them | `view_purchase_requests` to look, `create_purchase_requests` to ask |
| `purchase_orders.php` | Purchase orders: approve, order, receive and close | `approve_purchase_orders` or `fulfill_purchase_orders` |
| `pr_document.php` | A purchase request as a document | `approve_purchase_orders` |
| `vendors.php` | Vendor directory with contacts. `vendors_list.php` is its address in the menu | `view_vendors` |
| `setup_vault_vendors.php` | Add, edit and delete vendors | `manage_vendors` |
| `currencies.php` | Currencies, exchange rates and the limit for approving automatically | `manage_currencies` |

## Good to know

- Approving the cost and handling the delivery are two separate permissions, so they can be two different people.
- `po_invoice.php` opens the supplier invoice of an order, and `ajax_get_audit_details.php` the details of one stock movement. Both check the permission again.
- Who approves a purchase, and up to which amount, is in `inc/procurement.php`. Reordering when stock runs low is in `inc/reorder.php`, the stock status in `inc/stock_status.php`.
- The names in the last column are permissions. Give them to a role on the Roles page of People & Competence. They are all explained in [docs/dev/permissions.md](../docs/dev/permissions.md).
