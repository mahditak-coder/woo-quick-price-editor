# Security — Quick Price Editor for WooCommerce

## Access control

- Two dedicated capabilities: `wcqpe_manage_pricing` (Administrator, Shop Manager) and `wcqpe_restore_prices` (Administrator only). Capabilities are added on activation and removed on uninstall.
- Every admin POST handler calls `Admin::guardPost(capability, action)` which checks the capability and a nonce field `_wcqpe_nonce`.
- AJAX endpoints check a dedicated nonce and capability; responses contain only minimal, escaped fields.
- Settings and restore flows require the restore capability; enabling delete-on-uninstall or applying an import requires an explicit confirmation checkbox.
- Optional cap on percent decrease for roles without `wcqpe_restore_prices`.

## Input handling

- Inputs are unsanitized only through `Admin::scalarInput` (returns a string) and are then validated, cast, restricted to allowlists (fields, modes, roundings, statuses, filters) or sanitized before use.
- Product IDs must match `^\d+$`; price values pass `Products::cleanNumberInput` (Persian/Arabic digits, separators), `is_numeric` and `Pricing::normalizePrice` (finite, non-negative, bounded decimals).
- CSV uploads: `.csv`, `.txt`, `.tsv` only, `is_uploaded_file`, size ≤ 2 MB, read capped at 2 MB, parsed as data only. Row values are never executed; product resolution uses WooCommerce APIs.
- SQL uses `$wpdb->prepare` for all variable values; table names come from an allowlist (`Plugin::table`).

## Output handling

- All admin output is escaped with `esc_html`, `esc_attr`, `esc_url`, `esc_textarea` or an explicit `wp_kses_post` allowlist for prebuilt badge HTML.
- CSV exports neutralize cells starting with `=`, `+`, `-`, `@`, tab, CR or BOM, remove NUL bytes and are sent as attachments with `X-Content-Type-Options: nosniff`.
- Error messages are stripped of markup and truncated to 500 characters before storage/display.

## Data safety

- Conflict rule: an item is only applied when the live price equals the recorded before value; otherwise it becomes `conflict` and the newer price is preserved.
- Per-target MySQL named locks (`GET_LOCK`) serialize updates; leases and cursors make background chunks safe to retry and recover.
- Uninstall keeps data by default. Delete mode removes only `wcqpe_*` tables, options/transients, `_wcqpe_*` post meta, `wcqpe_*` cron hooks and Action Scheduler group `wcqpe`. Foreign plugin data is never touched.

## Privacy

No external HTTP requests, no telemetry, no credentials stored.
