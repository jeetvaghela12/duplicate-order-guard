# Duplicate Order Guard

A WooCommerce plugin that stops the same order from being placed twice by mistake.

## The problem

A shopper on a slow mobile network taps **Place order**. Nothing seems to happen, so they tap again, or go back and submit once more. The store now has two identical orders. The customer may be charged twice, and someone has to refund one order, answer an angry email and fix the stock numbers. The store owner usually notices only after it has happened.

Duplicate Order Guard catches the second submit at checkout, before the second order is created, and shows the shopper a clear message instead.

## How it works

When a shopper submits the checkout, the plugin builds a **fingerprint**: a SHA-256 hash of "who is buying what".

```
Shopper clicks "Place order"
        |
        v
Fingerprint = SHA-256( customer + cart items + total + currency )
        |
        v
Try to claim the fingerprint (one atomic INSERT into our table)
        |
   +----+--------------------+
   |                         |
 claimed (new)          already exists, so look at the row:
   |                      - checkout still running ......... BLOCK "Your order is already being processed"
   v                      - paid order inside the window ... BLOCK "You already placed this order (#123)"
 allow the checkout,      - failed, cancelled or old
 then save the new          pending order .................. ALLOW (the row is re-claimed)
 order ID on the row      - row expired ...................... ALLOW (the row is re-claimed)
```

Two time limits are used:

- **Lock time** (default 15 seconds) protects against double-clicks while the first request is still running.
- **Time window** (default 10 minutes) blocks a repeat of a paid order for this long after it was placed.

The fingerprint is made of:

| Part | How it is normalized |
| --- | --- |
| Version tag | `dog-v1`, so the format can change later without old rows matching |
| Site ID | `get_current_blog_id()`, so multisite stores never mix |
| Customer | Logged in: `user:ID`. Guest: billing email, trimmed and lowercased |
| Cart items | `product_id:variation_id:quantity` for each item, sorted |
| Total | Final cart total with 2 decimals (includes coupons, tax and shipping) |
| Currency | For example `INR` |
| Shipping address | Only when the setting is on; trimmed, lowercased and hashed |

The order number in the "already placed" message is shown only to the owner of that order: the same logged-in customer, or a guest with the same billing email. Everyone else sees the message without the number.

The guard only takes a lock when WooCommerce is really going to create an order. It does nothing when the form has errors, when another plugin or the payment gateway has added an error notice, or when the submit only updates totals (the "Update country / region" button when JavaScript is off).

## Design decisions and trade-offs

- **A custom table with a UNIQUE index, not transients.** With transients, two requests that arrive at the same moment can both read "nothing here" and both go on to create an order. Here the claim is a single `INSERT IGNORE` on a UNIQUE fingerprint column, so the database lets exactly one request win. Re-claiming an old row is an `UPDATE ... WHERE id = X AND state = Y AND expires_at = Z`, so only one request can re-claim it too.
- **Hashes only.** The table stores the SHA-256 fingerprint, the order ID and timestamps. No emails, names or addresses. Logs show only the first 10 characters of a fingerprint.
- **Fail open.** If our table is missing or the database reports an error, the plugin writes to the WooCommerce log and lets the checkout through. A broken guard must never stop real sales.
- **Shared guest email.** Two different guests who use the same email address are treated as the same customer. This is rare, and the worst case is that the second shopper is asked to wait a few minutes or change the cart. This is accepted on purpose and documented here.
- **Runs last.** The check runs on `woocommerce_after_checkout_validation` at priority 999, after WooCommerce and other plugins have validated the form.
- **HPOS ready.** Orders are read only through WooCommerce CRUD functions (`wc_get_order()`, `get_status()`), never through post meta.

## Settings

**WooCommerce > Settings > Advanced > Duplicate Order Guard**. There is also a **Settings** link under the plugin name on the Plugins page.

![Duplicate Order Guard settings](docs/settings.png)

| Setting | Default | Notes |
| --- | --- | --- |
| Enable | On | Master switch. |
| Mode | Block | **Monitor** never blocks. It only writes what would have been blocked to **WooCommerce > Status > Logs** (source `duplicate-order-guard`). Good for trying the plugin on a live store first. |
| Time window | 10 minutes | 1 to 120. |
| Lock time | 15 seconds | 5 to 120. |
| Paid order statuses | Processing, On hold, Completed | Orders in these statuses count as "already placed". Pending, failed and cancelled cannot be chosen, so a failed payment can always be retried. |
| Shipping address | Off | Turn on if customers often send the same items to different addresses, for example as gifts. |
| Messages | Built-in text | Leave empty to use the default. Basic HTML is allowed. The "already placed" message supports `{order_number}`. |

Values are checked when they are saved and again when they are read, so an out-of-range value can never break the guard.

Only users with the `manage_woocommerce` capability (Administrator, Shop Manager) can open the settings.

### For developers

| Filter | Arguments | Use |
| --- | --- | --- |
| `duplicate_order_guard_fingerprint_parts` | `$parts`, `$data` | Add or change fingerprint parts. |
| `duplicate_order_guard_should_block` | `$decision`, `$fingerprint`, `$data` | Override the final decision (`block`, `reason`, `order_id`). |

## Install and run locally

Needs [Node.js](https://nodejs.org) and [Docker](https://www.docker.com/products/docker-desktop/).

```bash
npm install -g @wordpress/env
wp-env start
```

Then open http://localhost:8888/wp-admin (user `admin`, password `password`). WooCommerce and this plugin are installed and active.

New WooCommerce stores use the Checkout block. This version supports the classic checkout only, so edit the Checkout page and replace the Checkout block with the shortcode `[woocommerce_checkout]`.

Requirements: WordPress 6.4+, WooCommerce 8.0+, PHP 7.4+. Tested with WooCommerce 11.3 on the latest WordPress (via wp-env).

## Tests and coding standards

Automated tests (PHPUnit) and PHPCS with the WordPress Coding Standards come in v0.2, together with a GitHub Actions workflow.

v0.1.0 was tested by hand on a local wp-env site with the classic checkout:

| # | Test | Result |
| --- | --- | --- |
| 1 | Place an order normally | Order created, fingerprint row saved |
| 2 | Place the same order again within the window | Blocked with "already placed (#number)" |
| 3 | Same items, different quantity | Allowed |
| 4 | Several fast submits (JavaScript off, slow network) | One order created, the other submits blocked |
| 5 | Payment failed, then retry | Retry allowed, row re-claimed for the new order |
| 6 | Monitor mode, repeat order | Order created and logged as "would have blocked" |
| 7 | Shop Manager and Subscriber open the settings | Shop Manager can, Subscriber gets "not allowed" |
| 8 | WooCommerce deactivated | Admin notice shown, site keeps working |
| – | Form error, then a quick corrected submit | Allowed, no false "already being processed" |

## Known limitations

- **Classic checkout only.** The Checkout block (Store API) is not supported yet. The plugin declares itself not compatible with it, so WooCommerce shows a warning. Planned for v0.3.
- Only shopper checkouts are checked. Orders created by admins, REST API orders and subscription renewals do not go through the shopper checkout.
- Duplicates created by payment gateway webhooks are the gateway's job, not this plugin's.
- Two guests sharing one email count as one customer (see above).
- If a checkout fails after our check for another reason, for example the payment gateway throws an error, the same cart is held for up to the lock time (15 seconds by default).
- Expired rows are re-used but not yet deleted, and the table and settings stay after the plugin is deleted. Daily cleanup and uninstall cleanup come in v0.2.

## Roadmap

- **v0.2:** PHPUnit tests, PHPCS, GitHub Actions CI, blocked attempts page with numbers, private order notes, daily cleanup, uninstall cleanup, privacy policy text.
- **v0.3:** Checkout block (Store API) support with the same rules, plus tests.
- **v0.4:** WP-CLI commands (`wp dog stats`, `wp dog cleanup`), translation file, `readme.txt` for the WordPress.org plugin directory.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
