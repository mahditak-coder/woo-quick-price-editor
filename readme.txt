=== WooCommerce Quick Price Editor ===
Contributors: mahditak-coder
Tags: woocommerce, price editor, bulk edit, bulk price, csv import, price history
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
WC requires at least: 8.5
WC tested up to: 11.3

Fast single and bulk price editing for WooCommerce: inline quick editor, complete product filters, price rounding, CSV import/export, safe previews, full price history and conflict-aware restore.

== Description ==

WooCommerce Quick Price Editor is an independent price-editing tool for WooCommerce. It is built for one job: changing product prices quickly and safely, with Persian (Jalali) dates, Persian digits and a right-to-left admin interface. WooCommerce stays the single source of truth for products and prices. The plugin makes no external HTTP requests and stores no credentials.

Key features:

* **Quick price editor**: filter or search products, edit regular and sale prices directly in a table and save all changes at once. Variable products show a focused view with every variation. Each change is validated, compared with the original value (stale edits become conflicts and are not saved), checked against active background operations, saved through WooCommerce CRUD and written to price history.
* **Bulk pricing**: select products from the filterable table, the AJAX quick search (name/SKU/ID) or typed IDs. Methods: percent increase/decrease, fixed amount increase/decrease and set-to-value, on regular or sale price. Optional **rounding** (nearest 1,000 / 5,000 / 10,000 / 100,000 or ending 999 / 9 / 90). Every change requires a preview with before/after values and skipped/conflict items.
* **Complete product filters**: search (name, ID, SKU), product type, category, tag, brand (when the `product_brand` taxonomy exists), attribute term, stock status and price range. "Select all products matching the current filter" works with the same filters (up to 2,000 products; variable products expand to all variations, up to 20,000 targets).
* **CSV import and export**: download a template or an export of current prices (simple products and variations), edit in Excel, then upload or paste CSV. Every import is previewed first; invalid rows are rejected with line numbers, sale price must be lower than regular price, duplicate rows and active-operation conflicts are skipped, and valid rows run in the background. All cells are protected against spreadsheet formula injection on export.
* **Background operation engine** using Action Scheduler (group `wcqpe`): chunked processing with cursor, leases, per-target MySQL named locks, next-chunk rescheduling, stale-operation recovery and final statuses (`completed`, `partial`, `failed`, `needs_review`).
* **Price history**: every change stores old value, new value, exact UTC time, actor, source (`quick`, `bulk`, `import`, `restore`), operation ID and restore linkage. Filters for product, field, source, actor, operation, text search and store-timezone date range (Jalali or Gregorian, with a Jalali calendar picker). Paginated, newest first, with safe CSV export.
* **Conflict-aware restore**: select history rows (up to 2,000) or use the one-click "restore all changes of this operation" action. Restore always shows a preview first; if the current price differs from the recorded new value, the item is a conflict and is never overwritten. Successful restores write a new history row linked through `restore_of_id`.
* **Reports**: operation summaries, per-item details, filters, safe CSV exports and AJAX status polling with a minimal escaped payload.
* **Dedicated capabilities** (`wcqpe_manage_pricing`, `wcqpe_restore_prices`), nonces on every admin POST/AJAX path, sanitized inputs, prepared SQL and escaped output.
* **Jalali date picker**, Persian digits in counters and formatted prices, responsive mobile layout and accessible labels/focus outlines.
* **Settings**: uninstall data policy (keep by default), maximum percent decrease for non-manager roles, retention days for events and finished operations (price history is never deleted automatically).
* **Isolated uninstall**: keep data by default; opt-in delete removes only this plugin's own tables (`wcqpe_*`), options/transients, post meta (`_wcqpe_*`), WP-Cron hooks and Action Scheduler group `wcqpe`.

== Installation ==

1. Upload the plugin ZIP to `/wp-content/plugins/` and activate it, or install the ZIP from WordPress Plugins → Add New → Upload Plugin.
2. Make sure WooCommerce (8.5 or later, including Action Scheduler) is active.
3. Open **ویرایشگر قیمت** in the WordPress admin menu. The screens are: داشبورد قیمت (`wcqpe`), ویرایش سریع قیمت (`wcqpe-quick`), قیمت‌گذاری گروهی (`wcqpe-bulk`), ورود و خروج CSV (`wcqpe-import`), تاریخچه قیمت (`wcqpe-history`) and گزارش عملیات (`wcqpe-reports`).
4. Edit prices directly in the quick editor, or select products in bulk pricing, review the preview, then apply. Applying queues a background operation; follow it on the Reports page.

== Frequently Asked Questions ==

= What happens if the price changes after a preview or after the quick editor page was loaded? =

The item verifies that the current price still equals the recorded original value. If it differs, the item is marked `conflict` and skipped; the newer price is never overwritten.

= Which products are supported? =

Simple products, variable products (all variations) and individual variations. Grouped and external products are not included in price targets.

= How does CSV import handle empty cells? =

An empty price cell means "no change". To remove a sale price, use the quick price editor (empty the sale field there). Invalid numbers, sale prices not lower than the regular price, duplicate rows and products with active operations are rejected in the preview with a clear message.

= Is the plugin compatible with HPOS? =

The plugin performs no order reads or writes at all. It declares WooCommerce custom order table (HPOS) compatibility; its schema and queries are limited to its own tables and WooCommerce product price APIs.

= What does uninstall remove? =

By default (keep data), uninstalling removes only this plugin's capability additions. If an Administrator explicitly enables "delete data on uninstall", uninstall also drops this plugin's own `wcqpe_*` tables, options/transients, `_wcqpe_*` post meta, `wcqpe_*` scheduled hooks and Action Scheduler group `wcqpe`.

== Screenshots ==

1. Dashboard with price counters, recent operations and quick links.
2. Quick price editor with inline regular and sale price inputs.
3. Bulk pricing with full filters, rounding and preview table.
4. CSV import with preview and validation notes.
5. Price history with filters, Jalali date picker and safe restore preview.

== Changelog ==

= 1.0.0 =
* First release as `woo-quick-price-editor`.
* Quick price editor: filterable inline table, focused single-product/variation editing, stale-change conflict detection, validation and history logging.
* Bulk pricing with complete filters (type, category, tag, brand, attribute, stock, price range), price rounding options, category/filter select-all and background operations.
* CSV import with template, current-price export, preview, token confirmation and conflict-aware background apply; CSV export for history, operations and items.
* Complete price history with Jalali/Gregorian date filters and visual Jalali calendar picker, safe CSV export and conflict-aware restore up to 2,000 rows; one-click restore from operation reports.
* Reports, settings (data policy, percent-decrease cap, retention), dedicated capabilities, nonces, isolated uninstall, PHPCS ruleset, POT builder, deterministic release ZIP and CI.

== Upgrade Notice ==

= 1.0.0 =
First release. No upgrade steps needed.
