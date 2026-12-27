# Changelog

All notable changes to Quick Price Editor for WooCommerce are documented here.

## [1.1.0] - 2026-12-27

Security and reliability audit fixes.

### Fixed

- Filter-based select-all now keeps the search term; bulk preview shows total count, min/max new price and paginates rows.
- Quick editor rejects invalid sale price text, keeps an untouched empty sale field as empty (so it never clears a sale added elsewhere), handles rows with no price, submits only changed rows and shows scheduled sale windows.
- Restore accepts an empty old sale price (removes the sale price), validates regular and sale restore together, and skips history rows that were already restored in one-click restore.
- Pricing rejects percent decreases >= 100%, zero results, direction-reversing rounding and a regular price below the current sale price.
- Decrease cap applies to the effective final decrease for all methods.
- Operation items are marked applying before saving and reconciled after a crash with an attempt cap; progress is counted once per chunk; creation is all-or-nothing.
- Operations can be paused, resumed and canceled from the report page.
- Action Scheduler recurring actions are scheduled on `action_scheduler_init`.
- CSV exports include a UTF-8 BOM; comma decimals follow the store separator; import matches the 10,000-row export limit.
- SKU filter search finds variation and numeric SKUs.

### Changed

- Renamed to Quick Price Editor for WooCommerce; added `Requires Plugins: woocommerce`; tested up to WooCommerce 11.4; admin page titles are translatable; POT copyright matches the author.

## [1.0.0] - 2026-12-27

First release as `woo-quick-price-editor`.

### Added

- Quick price editor page (`wcqpe-quick`): filterable inline table for regular and sale prices, focused view for simple products and all variations of a variable product, server-side validation, concurrent-change (stale original) detection, active-operation conflict checks and full history logging with source `quick`.
- Bulk pricing (`wcqpe-bulk`): preview-first rules (percent/fixed increase or decrease, set value) on regular or sale price with optional rounding (nearest 1,000 / 5,000 / 10,000 / 100,000, ending 999 / 9 / 90), category/tag/brand/attribute/stock/price-range/type/search filters, filter-based select-all (up to 2,000 products and 20,000 variation targets) and background execution.
- CSV import/export (`wcqpe-import`): template download, current-price export, upload or paste, preview with line-numbered rejections, duplicate-row protection, conflict detection, token confirmation and background apply through the operation engine.
- Price history: complete audit fields, source filters (`quick`, `bulk`, `import`, `restore`), Jalali/Gregorian date filters with a visual Jalali calendar picker, safe CSV export and conflict-aware restore for up to 2,000 rows; one-click restore from operation reports.
- Reports, dashboard counters, recent operations/events and settings (uninstall data policy, maximum percent decrease for non-manager roles, retention days for events and finished operations).
- Dedicated capabilities (`wcqpe_manage_pricing`, `wcqpe_restore_prices`), nonces on every admin POST/AJAX path, sanitized inputs, prepared SQL and escaped output.
- Own schema (`wcqpe_*` tables), options, post meta, hooks and Action Scheduler group; isolated uninstall (keep by default, opt-in delete of own data only).
- Tooling: focused PHPCS ruleset, POT builder, deterministic release ZIP with SHA-256, CI workflow (PHP 8.1/8.3; unit, build, integration) and tag-driven release workflow.
