# User Guide — Quick Price Editor for WooCommerce

## Menu

**ویرایشگر قیمت** in the WordPress admin contains six screens:

| Page | Slug | Capability |
|---|---|---|
| داشبورد قیمت | `wcqpe` | `wcqpe_manage_pricing` |
| ویرایش سریع قیمت | `wcqpe-quick` | `wcqpe_manage_pricing` |
| قیمت‌گذاری گروهی | `wcqpe-bulk` | `wcqpe_manage_pricing` |
| ورود و خروج CSV | `wcqpe-import` | `wcqpe_manage_pricing` |
| تاریخچه قیمت | `wcqpe-history` | view/export: pricing; restore: `wcqpe_restore_prices` |
| گزارش عملیات | `wcqpe-reports` | view/export: pricing; one-click restore preview: `wcqpe_restore_prices` |

## 1. Quick price editor (`ویرایش سریع قیمت`)

1. Filter products by search (name, ID, SKU), type, category, tag, brand, attribute, stock status or price range.
2. Edit **قیمت عادی** and **قیمت فروش** directly in the table. Leave a row untouched to skip it; empty the sale field to remove the sale price.
3. Click **ذخیره تغییرات**. Each changed field is validated (numbers, non-negative, sale < regular), compared with the loaded original value and checked against active background operations. Stale or conflicting rows are not saved and produce a message.
4. Variable products show a **ویرایش تنوع‌ها** link that opens a focused table of all variations of that product.
5. Every saved change is written to price history with source «ویرایش سریع».

## 2. Bulk pricing (`قیمت‌گذاری گروهی`)

1. Filter products with the filter bar. Select products using checkboxes, the AJAX quick search (name/SKU/ID) or typed IDs. Tick **«همه محصولات مطابق فیلتر فعلی انتخاب شوند»** to add every product matching the current filters (up to 2,000 products; variable products expand to all variations, up to 20,000 targets).
2. Choose price field (regular/sale), method (percent increase/decrease, fixed increase/decrease, set value), amount and optional **rounding** (nearest 1,000 / 5,000 / 10,000 / 100,000 or ending 999 / 9 / 90).
3. **ساخت پیش‌نمایش (بدون تغییر قیمت)** builds a 15-minute preview with a one-time token, showing before/after and each item status (`pending`, `skipped`, `conflict`, `failed`).
4. **تأیید و اجرای عملیات گروهی** queues a background operation and opens its report. The current price is verified again at execution time; newer prices are never overwritten.

## 3. CSV import and export (`ورود و خروج CSV`)

Columns: `product_id`, `variation_id`, `sku`, `regular_price`, `sale_price`.

- **خروجی CSV قیمت‌های فعلی** exports up to 10,000 simple products and variations.
- **دانلود قالب خالی CSV** downloads a template with one example row.
- Upload a `.csv/.txt/.tsv` file (max 2 MB) or paste CSV text, then **ساخت پیش‌نمایش**. Comma, semicolon and tab delimiters are detected; UTF-8 BOM and Persian/Arabic digits are accepted.
- Rows resolve by `product_id`, `variation_id` or `sku`. Variable parents require a variation row. Empty price cells mean "no change".
- Rejected rows are listed with CSV line numbers (invalid numbers, sale ≥ regular, missing products, duplicates). Items with active background operations are marked conflict.
- Confirm the explicit checkbox and click **تأیید و اجرای ورود CSV** to queue the background import.

## 4. Price history (`تاریخچه قیمت`)

- Every change stores old value, new value, UTC time, store time, Jalali time, actor, source and operation/restore links.
- Filters: text search (name/ID/SKU), product ID, field, source, actor ID, operation ID, and date range (Jalali `1405/10/06` or Gregorian `2026-12-27`). The date fields have a **تقویم** button that opens a Jalali calendar picker.
- **خروجی CSV امن** exports matching rows (up to 10,000).
- **Restore** (Administrator): select history rows and build a preview (up to 2,000 rows; one row per product/field). Items are restored only if the current price still equals the recorded new value; otherwise they become conflict and are preserved. Confirm to queue a background restore operation. Successful restores write a new history row with source «بازگردانی» and a link to the restored row.

## 5. Reports (`گزارش عملیات`)

Operation list with type/status filters, item counts, CSV exports and detail view with per-item before/after, status, error and timestamps. Active operations poll their status through a read-only AJAX endpoint. A finished bulk/import/restore operation with applied items shows **«بازگردانی همه تغییرات این عملیات (با پیش‌نمایش امن)»** for Administrators, which opens the standard restore preview on the History page.

## 6. Settings and data policy (`داشبورد قیمت`)

Only Administrators (`wcqpe_restore_prices`) can change settings:

- Delete data on uninstall (default: keep). Enabling requires the explicit confirmation checkbox.
- Maximum percent decrease for roles without the restore capability (default 0 = no cap).
- Retention days for events and finished operations (default 0 = keep forever). Daily cleanup never deletes price history.

## Background processing

Action Scheduler hooks in group `wcqpe`: `wcqpe_process_operation` (chunks of up to 20 items; filter `wcqpe_operation_chunk_size` 1–100), `wcqpe_recover` (every 5 minutes, stale operations re-queued, never processed inline), `wcqpe_cleanup` (daily retention). Each chunk claims a 120-second lease, advances a cursor, locks each target with a MySQL named lock and verifies the current price before saving.

## Uninstall

- Keep mode (default): only capabilities are removed; all data stays.
- Delete mode: removes only `wcqpe_*` tables, options/transients, `_wcqpe_*` post meta, `wcqpe_*` cron hooks and Action Scheduler group `wcqpe`. Data from other plugins is never touched.
