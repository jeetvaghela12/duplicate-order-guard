# Duplicate Order Guard

![WordPress 6.4+](https://img.shields.io/badge/WordPress-6.4%2B-21759b)
![WooCommerce 8.0+](https://img.shields.io/badge/WooCommerce-8.0%2B-7f54b3)
![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-green)
[![Lint](https://github.com/jeetvaghela12/duplicate-order-guard/actions/workflows/lint.yml/badge.svg)](https://github.com/jeetvaghela12/duplicate-order-guard/actions/workflows/lint.yml)

A small WooCommerce plugin that stops the same order from being placed twice by mistake.

![Message shown to a shopper who tries to place the same order again](docs/blocked-message.png)

## The problem

A shopper on a slow mobile network taps **Place order**. Nothing seems to happen, so they tap again, or go back and submit once more. Now the store has two identical orders. The customer may be charged twice, and someone has to refund one order, answer an angry email and fix the stock.

This is easy to reproduce. On a local test store without this plugin, sending the same checkout 3 times at once created **2 or 3 orders** every time (see [Try it yourself](#try-it-yourself)).

## What the plugin does

- Catches the second submit **before** the second order is created, and shows the shopper a clear message instead.
- Blocks a repeat of a paid order for a few minutes (10 by default). The message includes the order number, so the shopper knows the first order went through.
- Still lets shoppers retry when a payment failed, and still lets them buy the same thing again with a different cart or after the time window.
- Never stops real sales if something goes wrong: on a database error it logs the problem and lets the checkout through.
- **Flag mode:** if a duplicate gets created anyway (for example on the Checkout block, which blocking does not cover yet), the extra paid order is put **On hold** with a note, and the store owner gets an email. It is not shipped by mistake, and nothing is cancelled or refunded without a person looking at it.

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

A pending order created only seconds ago (less than the lock time) also counts as "still running", because its payment is usually still in progress.

The fingerprint is made of:

| Part | How it is normalized |
| --- | --- |
| Version tag | `dog-v1`, so the format can change later without old rows matching |
| Site ID | `get_current_blog_id()`, so stores on one multisite never mix |
| Customer | Logged in: `user:ID`. Guest: billing email, trimmed and lowercased |
| Cart items | `product_id:variation_id:quantity` for each item, sorted |
| Total | Final cart total with 2 decimals (includes coupons, tax and shipping) |
| Currency | For example `INR` |
| Shipping address | Only when the setting is on. Trimmed, lowercased and hashed |

The order number in the "already placed" message is shown only to the owner of that order: the same logged-in customer, or a guest order with the same billing email. Everyone else sees the message without the number.

The guard only takes a lock when WooCommerce is really going to create an order. It does nothing when the form has errors, when the payment gateway or another plugin has added an error notice, or when the submit only updates totals.

### Flag mode

Blocking happens before an order exists. Flag mode is a second safety net that runs after an order is paid, so it works with the classic checkout and the Checkout block alike.

```
Order goes from "not paid" to a paid status (Processing by default)
        |
        v
Placed by a shopper? (created_via is "checkout" or "store-api")
        |
        v
Look for an earlier paid order from the same customer inside the time window
with the same fingerprint (customer + items + total + currency)
        |
   +----+-------------------+
   |                        |
 found                  not found
   |                        |
   v                        v
 put THIS order On hold,  check once more after 60 seconds
 add a note, email the    (Action Scheduler), because orders paid at
 site admin               the very same moment cannot see each other yet
```

- Only the later order is flagged. The first order is never touched, so the real order still ships.
- Orders created by staff in the admin or through the REST API are never flagged.
- In Monitor mode, flag mode only writes "would have flagged" to the log.
- The flagged order gets a private note that names the earlier order and how far apart they were placed, and the meta key `_duplicate_order_guard_duplicate_of` with the earlier order ID.
- The plugin never cancels or refunds. The store owner compares the two orders and decides.

![Note on a flagged order](docs/flagged-order-note.png)

### For AI agents (WooCommerce MCP)

WooCommerce 11.3 added an experimental API that lets extensions add their own data to WooCommerce abilities, which AI agents use through the WooCommerce MCP server. Duplicate Order Guard uses it, so an agent that reads orders can see which ones were flagged and why.

Turn on **Extensible abilities** under **WooCommerce > Settings > Advanced > Features** (experimental). Then `woocommerce/orders-query` gets:

| What | Where | Value |
| --- | --- | --- |
| Field | `extensions.duplicate_order_guard.duplicate_of` on each order | ID of the earlier order. Missing when the order was not flagged. |
| Filter | `filters.extensions.duplicate_order_guard.flagged` | `true`: only flagged orders. `false`: leave them out. |

For example, "show me orders that may be duplicates" becomes:

```json
{ "filters": { "extensions": { "duplicate_order_guard": { "flagged": true } } } }
```

Each order in the answer then has `"extensions": { "duplicate_order_guard": { "duplicate_of": 12 } }`. With the feature off, nothing changes.

WooCommerce 11.3 and 11.4 expect the field schema under different names (`schema` and `output_schema`). The plugin checks the WooCommerce version and uses the right one, as the WooCommerce team suggested in [discussion #70044](https://github.com/woocommerce/woocommerce/discussions/70044).

**This WooCommerce API is experimental.** The WooCommerce team says not to rely on it in production yet, because its shape can still change between releases. Use this part of the plugin for trying things out. Flag mode itself does not depend on it.

## Design decisions and trade-offs

- **A custom table with a UNIQUE index, not transients.** With transients, two requests that arrive at the same moment can both read "nothing here" and both go on to create an order. Here the claim is a single `INSERT IGNORE` on a UNIQUE fingerprint column, so the database lets exactly one request win. Re-claiming an old row is an `UPDATE ... WHERE id = X AND state = Y AND expires_at = Z`, so only one request can re-claim it too.
- **Hashes only.** The table stores the SHA-256 fingerprint, the order ID and timestamps. No emails, names or addresses. Logs show only the first 10 characters of a fingerprint.
- **Fail open.** If our table is missing or the database reports an error, the plugin writes to the WooCommerce log and lets the checkout through. A broken guard must never stop real sales.
- **Shared guest email.** Two different guests who use the same email address are treated as the same customer. This is rare, and the worst case is that the second shopper is asked to wait a few minutes or change the cart. I accepted this on purpose.
- **Runs last.** The check runs on `woocommerce_after_checkout_validation` at priority 999, after WooCommerce and other plugins have validated the form.
- **HPOS ready.** Orders are read only through WooCommerce CRUD functions (`wc_get_order()`, `get_status()`), never through post meta.
- **WordPress APIs first.** The settings screen uses the WooCommerce settings API, so the nonce, the capability check and saving are handled by WooCommerce. Every SQL query goes through `$wpdb->prepare()`.

## Settings

**WooCommerce > Settings > Advanced > Duplicate Order Guard**. There is also a **Settings** link under the plugin name on the Plugins page.

![Duplicate Order Guard settings](docs/settings.png)

| Setting | Default | Notes |
| --- | --- | --- |
| Enable | On | Master switch. |
| Mode | Block | **Monitor** never blocks or flags. It only writes what would have been blocked or flagged to **WooCommerce > Status > Logs** (source `duplicate-order-guard`). Good for trying the plugin on a live store first. |
| Flag duplicates | On | Puts a paid repeat order On hold, adds a note and emails the site admin. Works with the classic checkout and the Checkout block. |
| Time window | 10 minutes | 1 to 120. Used for blocking and for flagging. |
| Lock time | 15 seconds | 5 to 120. |
| Paid order statuses | Processing, On hold, Completed | Orders in these statuses count as "already placed". Pending, failed and cancelled cannot be chosen, so a failed payment can always be retried. |
| Shipping address | Off | Turn on if customers often send the same items to different addresses, for example as gifts. |
| Messages | Built-in text | Leave empty to use the default. Basic HTML is allowed. The "already placed" message supports `{order_number}`. |

Values are checked when they are saved and again when they are read, so an out-of-range value can never break the guard. Only users with the `manage_woocommerce` capability (Administrator, Shop Manager) can open the settings.

### For developers

| Filter | Arguments | Use |
| --- | --- | --- |
| `duplicate_order_guard_fingerprint_parts` | `$parts`, `$data` | Add or change fingerprint parts. |
| `duplicate_order_guard_should_block` | `$decision`, `$fingerprint`, `$data` | Override the final decision (`block`, `reason`, `order_id`). |
| `duplicate_order_guard_order_fingerprint_parts` | `$parts`, `$order` | Add or change fingerprint parts of a saved order (flag mode). |
| `duplicate_order_guard_flag_sources` | `$sources`, `$order` | Which `created_via` values flag mode checks. Default `checkout` and `store-api`. |
| `duplicate_order_guard_flag_email_recipient` | `$recipient`, `$order`, `$original` | Who gets the "possible duplicate" email. Return an empty string to send none. |

| Action | Arguments | Use |
| --- | --- | --- |
| `duplicate_order_guard_flagged` | `$order`, `$original` | Runs after an order was put on hold as a possible duplicate. For example, send a Slack message. |

## Install

**On a store:** download **Source code (zip)** from the [latest release](https://github.com/jeetvaghela12/duplicate-order-guard/releases), then go to **Plugins > Add New Plugin > Upload Plugin**. WooCommerce must be active.

**For development:** needs [Node.js](https://nodejs.org) and [Docker](https://www.docker.com/products/docker-desktop/).

```bash
git clone https://github.com/jeetvaghela12/duplicate-order-guard.git
cd duplicate-order-guard
npm install -g @wordpress/env
wp-env start
```

Then open http://localhost:8888/wp-admin (user `admin`, password `password`). WooCommerce and this plugin are installed and active.

New WooCommerce stores use the Checkout block. Blocking supports the classic checkout only (flag mode works with both), so to try blocking, edit the Checkout page, select the Checkout block and choose **Switch to classic checkout**. Or do it with WP-CLI (7 is the Checkout page ID on a fresh wp-env site):

```bash
wp-env run cli wp post update 7 --post_content="[woocommerce_checkout]"
```

Requirements: WordPress 6.4+, WooCommerce 8.0+, PHP 7.4+.

## Try it yourself

`tools/double-submit.py` sends the same checkout several times at once, like an impatient shopper on a slow connection. It needs only Python 3. Use it on a local test store with Cash on delivery turned on.

```bash
# Classic checkout (needs the [woocommerce_checkout] page)
python3 tools/double-submit.py --product 12

# Checkout block (Store API)
python3 tools/double-submit.py --product 12 --store-api
```

Results on a local test store with WooCommerce 11.3.1 (3 requests at once, a new cart for each run):

| | Orders created per run |
| --- | --- |
| Classic checkout, plugin off | 2, 3, 3 |
| Classic checkout, plugin on | 1, 1, 1, 1, 1 |
| Checkout block (Store API), plugin on, before flag mode | 3, 2, 2 (blocking does not cover it yet, see [Known limitations](#known-limitations)) |
| Checkout block (Store API), plugin on, flag mode on | 2 orders: 1 Processing, 1 On hold. With 5 requests at once: 5 orders, 1 Processing, 4 On hold |

With flag mode on, check the order statuses after the run:

```bash
wp-env run cli -- wp wc shop_order list --user=1 --fields=id,status,created_via --per_page=10
```

## Testing

v0.1.0 was tested on a local store with WordPress 7.1.5, WooCommerce 11.3.1, PHP 8.3 and HPOS (custom order tables) on, using the classic checkout. Tests were done in the browser, with WP-CLI, and with small scripts that send real checkout requests.

| # | Test | Result |
| --- | --- | --- |
| 1 | Place an order normally | Order created, fingerprint row saved with the order ID |
| 2 | Place the same order again inside the window | Blocked with "already placed (#number)" |
| 3 | Same items, different quantity | Allowed |
| 4 | 3 submits at the same moment, repeated 10 times | Exactly 1 order every time, the other submits blocked |
| 5 | Payment failed, then retry | Retry allowed, row re-claimed for the new order |
| 6 | Pending order created a few seconds ago, same checkout again | Blocked as "already being processed" |
| 7 | Form error, then a quick corrected submit | Allowed, no false "already being processed" |
| 8 | "Update totals" submit, then a real submit | Allowed, the first submit takes no lock |
| 9 | Monitor mode, repeat order | Order created and logged as "would have blocked" |
| 10 | Guard turned off | Never blocks |
| 11 | Logged-in customer repeats an order | Blocked, with their own order number |
| 12 | Our table removed | Checkout still works, error written to the WooCommerce log |
| 13 | Settings set to 0, 999, -5 or text | Kept inside the allowed range (text becomes the default) |
| 14 | Shop Manager and Subscriber open the settings | Shop Manager can, Subscriber gets "not allowed" (403) |
| 15 | WooCommerce deactivated | Admin notice shown, site keeps working |

Flag mode was tested on the same store (WooCommerce 11.3.1), with both order storage options (HPOS and the older posts storage), using WP-CLI scripts and real Checkout block requests from `tools/double-submit.py`.

| # | Test | Result |
| --- | --- | --- |
| F1 | First paid order | Stays Processing |
| F2 | Same customer and items, paid a moment later | On hold, note names the first order, one email sent, first order untouched |
| F3 | Same customer, different quantity | Not flagged |
| F4 | Different customer, same items | Not flagged |
| F5 | Same order created in the admin | Not flagged |
| F6 | Checkout block (`store-api`) repeat | Flagged, points at the earliest order |
| F7 | Later order paid before the earlier one | Not flagged at first, flagged by the second check after 60 seconds. The earlier order is never flagged |
| F8 | Original and repeat both On hold (for example bank transfer) | Repeat gets the note and the duplicate meta |
| F9 | Logged-in customer, different billing emails | Flagged (matched by account) |
| F10 | Monitor mode | Order stays Processing, "would have flagged" in the log |
| F11 | Flag duplicates turned off | Never flags |
| F12 | Repeat outside the time window | Not flagged |
| F13 | Card-style payment (`payment_complete()`) | Flagged, paid date kept |

The agent field and filter were tested with WP-CLI through `wp_get_ability( 'woocommerce/orders-query' )` on WooCommerce 11.3.1 and 11.4.0-beta.2, with Extensible abilities on.

| # | Test | Result |
| --- | --- | --- |
| A1 | Read a flagged order and its original | Flagged order has `duplicate_of` with the original ID. The original has no field |
| A2 | Filter `flagged: true` | Only flagged orders |
| A3 | Filter `flagged: false` | Flagged orders left out, the original still listed |

Every push runs three checks in GitHub Actions: PHPCS with the WordPress Coding Standards (ruleset in `phpcs.xml.dist`), a PHP 7.4+ compatibility check, and a syntax check on PHP 7.4 to 8.4. To run the coding standards on your computer:

```bash
composer install
composer lint
```

### Automated tests (PHPUnit)

The `tests/` folder has 44 PHPUnit tests. They check the fingerprint, the database table, the checkout guard's decision rules, flag mode (most of F1 to F13 above), the settings, and the agent field and filter. They run against real WordPress and WooCommerce, with the HPOS order tables and with the older posts storage.

To run them with wp-env. They use the separate tests site (port 8889), so your development site is not touched:

```bash
wp-env start
wp-env run tests-cli --env-cwd=wp-content/plugins/duplicate-order-guard composer install
wp-env run tests-cli --env-cwd=wp-content/plugins/duplicate-order-guard -- php -d memory_limit=512M vendor/bin/phpunit
```

To run them with the HPOS order tables:

```bash
wp-env run tests-cli --env-cwd=wp-content/plugins/duplicate-order-guard -- env WC_HPOS=1 php -d memory_limit=512M vendor/bin/phpunit
```

Without wp-env, set `WP_TESTS_DIR` to a WordPress test library and put WooCommerce in that site's plugins folder (or set `WOOCOMMERCE_DIR`), then run `composer test`.

## Known limitations

- **Blocking works with the classic checkout only.** On the Checkout block (Store API) the duplicate is still created, but flag mode puts it On hold. The plugin still declares itself not compatible with the Checkout block, so WooCommerce shows a warning. Blocking for the Checkout block is planned for v0.4.
- Flag mode runs after payment, so a card may already be charged twice and the customer may already have the "order received" email for the second order. The store owner still needs to refund it. Flag mode makes sure it is noticed and not shipped.
- Flag mode runs in the same request, right after the order becomes paid. Other code that runs at the exact moment an order becomes Processing (for example a plugin that pushes the order to a warehouse instantly) runs before it. Services that pick up orders a little later, or check the status again before shipping, see On hold.
- The second check uses Action Scheduler, which runs on WP-Cron. On a store where WP-Cron does not run, orders paid at the very same moment may not be flagged.
- Only shopper checkouts are checked. Orders created by admins, REST API orders and subscription renewals do not go through the shopper checkout.
- Duplicates created by payment gateway webhooks are the gateway's job, not this plugin's.
- Two guests sharing one email count as one customer (see above).
- If a checkout fails after our check for another reason, for example the payment gateway throws an error, the same cart is held for up to the lock time (15 seconds by default).
- Expired rows are re-used but not yet deleted, and the table and settings stay after the plugin is deleted. Daily cleanup and uninstall cleanup come in v0.3.

## Roadmap

- **v0.2 (released):** Flag mode for the classic checkout and the Checkout block, and flagged orders for AI agents through WooCommerce abilities.
- **v0.3:** PHPUnit tests (44 so far, next: run them in GitHub Actions), a blocked attempts page, daily cleanup, uninstall cleanup, privacy policy text.
- **v0.4:** Blocking on the Checkout block (Store API) with the same rules, plus tests.
- **v0.5:** WP-CLI commands, translation file, `readme.txt` for the WordPress.org plugin directory.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
