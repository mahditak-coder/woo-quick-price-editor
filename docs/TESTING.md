# Testing — Quick Price Editor for WooCommerce

## Unit tests (no WordPress needed)

```bash
composer test:unit
```

Covers `Pricing` (rule validation, computation, rounding, summary/hash), `Jalali` (conversions, digit normalization, date parsing, formatting), CSV safety and rounding helpers. Runs in CI for PHP 8.1 and 8.3.

## Lint and static checks

```bash
composer lint
```

- `php -l` on all PHP files.
- `node --check` on JavaScript files when Node is available.
- Focused PHPCS ruleset (`phpcs.xml.dist`): security escaping, redirects, capability checks, strict in_array, forbidden functions, i18n text domain.

## POT freshness and build

```bash
composer pot:check
composer build
```

`bin/build-plugin.sh` builds a deterministic runtime-only ZIP in `build/` (fixed timestamps, sorted entries, no tests/docs/vendor) plus a `.sha256` file and verifies zip integrity and entry allowlist.

## Integration tests (WordPress + WooCommerce + MySQL)

CI runs them on WordPress 7.2 with WooCommerce 11.3 and MySQL 8.0. To run locally, set:

- `WCQPE_TEST_WP_CORE_DIR`: disposable WordPress directory containing WooCommerce.
- `WCQPE_TEST_DB_NAME` (must contain `test`, `qa`, `sandbox` or `ci`), `WCQPE_TEST_DB_USER`, `WCQPE_TEST_DB_PASSWORD`, `WCQPE_TEST_DB_HOST`.

```bash
composer test:integration
composer test:stateful
```

Covered: plugin boot/schema, operation engine (plans, chunking, leases, recovery, conflicts, finalize statuses), bulk plan, history filters/export/restore, admin guards (capability + nonce), menu pages, AJAX product search, bulk preview/apply, quick edit save/validation/stale conflict, CSV import preview/apply/conflict, one-click operation restore, percent cap, retention cleanup, uninstall keep/delete modes and foreign-data isolation.
