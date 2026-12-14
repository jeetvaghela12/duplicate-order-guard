# Changelog

All notable changes to this project are listed here. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- PHPUnit tests: 44 tests for the fingerprint, the database table, the checkout guard's decision rules, flag mode, the settings, and the agent field and filter. They run against real WordPress and WooCommerce, with HPOS order tables (`WC_HPOS=1`) or the older posts storage.
- `composer test` runs them.

### Changed

- AI agents: pick the field schema key for the running WooCommerce version (`schema` before 11.4, `output_schema` from 11.4) instead of passing both, as the WooCommerce team suggested in woocommerce/woocommerce#70044.
- README: say clearly that the Extensible abilities API is experimental and should not be relied on in production yet.
- wp-env now starts the tests site too (port 8889). The PHPUnit tests run there, in its own database, so they never touch the development site.

## [0.2.0] - 2026-12-12

### Added

- `tools/double-submit.py`, a small script that sends the same checkout several times at once, to reproduce the problem and check the fix.
- `phpcs.xml.dist` with the WordPress Coding Standards ruleset used for this plugin.
- Screenshot of the message a shopper sees.
- `--store-api` option for `tools/double-submit.py`, to send the same Checkout block (Store API) checkout several times at once.
- GitHub Actions workflow that runs PHPCS (WordPress Coding Standards), a PHP 7.4+ compatibility check and a syntax check on PHP 7.4 to 8.4.
- `composer.json` with the coding standards tools, and a `composer lint` command.
- Flag mode: when a paid order repeats a paid order from the same customer inside the time window, the later order is put On hold with a private note, and the site admin gets an email. Works with the classic checkout and the Checkout block. The plugin never cancels or refunds. On by default, with a "Flag duplicates" setting to turn it off. Monitor mode only logs it.
- A second flag check 60 seconds after payment (Action Scheduler), for orders paid at the very same moment.
- AI agents: with WooCommerce's experimental Extensible abilities feature on, `woocommerce/orders-query` returns `extensions.duplicate_order_guard.duplicate_of` on flagged orders and accepts the filter `filters.extensions.duplicate_order_guard.flagged`. Works on WooCommerce 11.3 and 11.4.
- Screenshot of the note on a flagged order.
- Filters `duplicate_order_guard_order_fingerprint_parts`, `duplicate_order_guard_flag_sources` and `duplicate_order_guard_flag_email_recipient`, and the action `duplicate_order_guard_flagged`.

### Changed

- README: test results, "Try it yourself" section and install steps.
- README and settings text: blocking works with the classic checkout, flagging works with both checkouts.
- Settings screenshot now shows the "Flag duplicates" setting.
- Plugin header: `WC tested up to: 11.3`.
- Plugin header: removed `Domain Path`, because there is no `languages` folder yet.

### Fixed

- The autoloader comment named a class that does not exist.

## [0.1.0] - 2026-11-28

### Added

- Fingerprint of customer, cart items, total and currency (and optionally the shipping address), stored only as a SHA-256 hash.
- Custom table with an atomic claim (`INSERT IGNORE` on a UNIQUE index) and a race-free re-claim.
- Classic checkout guard that blocks a second submit while the first checkout is still running, and blocks a repeat of a paid order inside the time window.
- "Already placed" message with the order number, shown only to the owner of that order.
- Fair retry after a failed, cancelled or old pending order, an expired row or a deleted order.
- A pending order created moments ago counts as still in progress.
- No lock when WooCommerce will not create the order: form errors, error notices and "update totals" submits.
- Settings section under WooCommerce > Settings > Advanced, with values checked on save, and a Settings link on the Plugins page.
- Monitor mode that logs what would have been blocked, without blocking.
- Fail open: database errors are logged and the checkout is allowed.
- HPOS compatibility declared. The Checkout block is declared not compatible yet.

[Unreleased]: https://github.com/jeetvaghela12/duplicate-order-guard/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/jeetvaghela12/duplicate-order-guard/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/jeetvaghela12/duplicate-order-guard/releases/tag/v0.1.0
