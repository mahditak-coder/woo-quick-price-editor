# Changelog

All notable changes to WooCommerce Quick Price Editor are documented here.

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
