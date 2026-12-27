# Architecture — Quick Price Editor for WooCommerce

## Scope

One product, one job: editing WooCommerce prices quickly and safely. Namespace `WCQPE`, prefix `wcqpe_`, text domain `woo-quick-price-editor`, own schema (`wcqpe_operations`, `wcqpe_operation_items`, `wcqpe_price_history`, `wcqpe_events`), own options (`wcqpe_*`), own capabilities (`wcqpe_manage_pricing`, `wcqpe_restore_prices`), own Action Scheduler group (`wcqpe`). No outbound requests, no credentials, no campaign code.

## Runtime components

All classes live in `includes/` and load through the `WCQPE\*` → `includes/class-*.php` autoloader.

| Class | Responsibility |
|---|---|
| `Plugin` | Bootstrap, constants, HPOS declaration, table allowlist, Action Scheduler availability, UTC helper, capability grants. |
| `Install` | Activation, `dbDelta` schema, defaults, recurring schedules, deactivation cleanup, schema upgrade. |
| `Uninstall` | Keep/delete policy. Removes only own capabilities, tables, options/transients, post meta, cron hooks and AS group `wcqpe`; multisite-aware. |
| `Pricing` | Rule validation (field, mode, amount, rounding), price normalization/comparison, rounding application, rule computation, summary and hash. |
| `Schedule` | Store-timezone ↔ UTC conversion with validation, UTC formatting. |
| `Jalali` | Jalali calendar conversion, Persian/Arabic digit normalization, mixed date parsing and Jalali display. |
| `Csv` | Safe CSV builder neutralizing spreadsheet formula prefixes and NUL bytes. |
| `Events` | Event log with severity, message, sanitized JSON context and operation reference. |
| `Products` | Product/variation loading via CRUD APIs, snapshots, target expansion, full product filters (search, type, category, tag, brand, attribute, stock, price range), admin listing and search. |
| `Quick_Edit` | Validation and saving of quick-edit rows: before/after comparison, stale-original conflict, active-operation conflict, WooCommerce save, history rows (source `quick`). |
| `Import` | CSV parsing (comma/semicolon/tab, BOM, Persian digits), header aliases, target resolution by product ID / variation ID / SKU, row validation, duplicate detection, conflict marking, preview plan and current-price export. |
| `History` | Price-history insert/query/filter/search/pagination, capped export rows, source/field/actor labels. |
| `Operations` | Bulk/import/restore plans, persistence, duplicate collapse, chunked lease/cursor engine, per-target MySQL locks, conflict verification, history writes, final statuses, stale recovery, retention cleanup. |
| `Hooks` | Registers `wcqpe_process_operation`, `wcqpe_recover`, `wcqpe_cleanup`. |
| `Admin` | Menu (6 pages), assets and localized strings, capability/nonce guards, flash notices, redirect helper, shared UI helpers (filters, rule fields, pagination, event table, badges). |
| `Admin_Quick` | Quick editor page, focused product/variation view, save handler. |
| `Admin_Bulk` | Bulk preview/apply handlers, AJAX product search, product picker and preview table. |
| `Admin_Import` | Template, current export, preview/apply handlers and preview table. |
| `Admin_History` | History filters/table, Jalali picker inputs, restore preview/apply, safe CSV export. |
| `Admin_Reports` | Operation list/detail, item filters, safe CSV exports, AJAX status polling, one-click restore preview. |
| `Admin_Dashboard` | Counters, recent activity, quick links, settings. |

## Data flow

1. **Quick edit**: table → `Admin_Quick::handleSave` → `Quick_Edit::save` → validation and conflict checks → WooCommerce CRUD save → `History::log(source=quick)` → `Events::log`.
2. **Bulk**: filters/selection → `Operations::buildBulkPlan` (no writes) → transient preview with one-time token → `createFromBulkPlan` → Action Scheduler chunks → per-chunk lease, per-target MySQL lock, current-price verification, save, history (`bulk`), finalize.
3. **Import**: CSV/file → `Import::buildPlan` (no writes) → preview with token → explicit confirmation → `createFromImportPlan` → same background engine → history (`import`).
4. **Restore**: selected history rows or one-click operation restore → `Operations::buildRestorePlan` (conflict-aware preview) → confirmation → `createFromRestorePlan` → background engine → history (`restore`, `restore_of_id`).

## Safety invariants

- Nothing changes prices without a preview and confirmation, except the quick editor which shows the current values as the preview and rejects stale edits.
- Every applied item verifies the current price equals the recorded before value; newer changes become `conflict` and are preserved.
- Sale price must be lower than regular price; invalid or unchanged values are skipped with a reason.
- All bulk/import/restore work runs in Action Scheduler group `wcqpe`; nothing heavy runs inline in a normal admin request.
