# Quick Price Editor for WooCommerce

Fast, safe price editing for WooCommerce: inline quick editor, bulk pricing with full filters and rounding, CSV import/export, complete price history and conflict-aware restore. Persian (Jalali) dates, Persian digits and RTL admin UI.

This is the **price editor** product. The campaign/discount engine is a separate product and does not share tables, options, capabilities or hooks with this plugin.

## Features

- **Quick price editor** (`wcqpe-quick`): inline regular/sale price table with filters, focused variable-product view, validation, stale-change conflicts and history logging.
- **Bulk pricing** (`wcqpe-bulk`): preview-first percent/fixed/set rules with rounding (nearest 1,000 / 5,000 / 10,000 / 100,000, ending 999 / 9 / 90), full product filters and filter-based select-all, executed in the background through Action Scheduler.
- **CSV import/export** (`wcqpe-import`): template download, current-price export, paste or upload with preview, per-line errors, duplicate/conflict handling and confirmed background apply.
- **Price history** (`wcqpe-history`): every change with actor, source (`quick`, `bulk`, `import`, `restore`), operation link and restore link; Jalali/Gregorian date filters with a calendar picker; safe CSV export; previewed restore up to 2,000 rows.
- **Reports** (`wcqpe-reports`): operation summaries, item details, filters, safe CSV exports, AJAX status polling and one-click restorable operation preview.
- **Dashboard** (`wcqpe`): counters, recent operations/events, quick links and administrator settings (uninstall data policy, percent-decrease cap for non-managers, retention days).

## Requirements

- WordPress 6.5+
- WooCommerce 8.5+ (with Action Scheduler)
- PHP 8.1+

## Development

```bash
composer install
composer lint        # PHP syntax, JS syntax and focused WPCS
composer test:unit   # pure unit tests (Pricing, rounding, CSV, Jalali)
composer pot:check   # verify POT freshness
composer build       # deterministic build/woo-quick-price-editor-<version>.zip + .sha256
composer check       # lint + pot:check + unit + build
```

Integration and stateful tests need a disposable WordPress + WooCommerce + MySQL environment; see [docs/TESTING.md](docs/TESTING.md).

## Documentation

- [User guide](docs/USER-GUIDE.md)
- [Architecture](docs/ARCHITECTURE.md)
- [Security](docs/SECURITY.md)
- [Testing](docs/TESTING.md)

## License

GPL-2.0-or-later.
