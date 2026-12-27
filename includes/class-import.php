<?php
/**
 * CSV import planning and current-price export. Parses a CSV file or pasted
 * text, validates every row, resolves products by ID or SKU and builds a
 * previewed, conflict-aware plan. No price is changed here.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Import
{
    public const MAX_ROWS = 10000;
    public const MAX_BYTES = 2097152;
    public const COLUMNS = ['product_id', 'variation_id', 'sku', 'regular_price', 'sale_price'];

    /**
     * @return array<string, string>
     */
    public static function columnAliases(): array
    {
        return [
            'product_id' => 'product_id',
            'id' => 'product_id',
            'product' => 'product_id',
            'شناسه محصول' => 'product_id',
            'variation_id' => 'variation_id',
            'variation' => 'variation_id',
            'شناسه تنوع' => 'variation_id',
            'sku' => 'sku',
            'کد sku' => 'sku',
            'regular_price' => 'regular_price',
            'regular' => 'regular_price',
            'قیمت عادی' => 'regular_price',
            'sale_price' => 'sale_price',
            'sale' => 'sale_price',
            'قیمت فروش' => 'sale_price',
            'قیمت ویژه' => 'sale_price',
        ];
    }

    public static function templateCsv(): string
    {
        return Csv::build(
            ['product_id', 'variation_id', 'sku', 'regular_price', 'sale_price'],
            [[123, 0, 'SKU-123', '1500000', '1290000']]
        );
    }

    /**
     * Parses CSV text into an associative plan.
     *
     * @return array{ok:bool, items?:array<int, array<string, mixed>>, total_rows?:int, skipped_rows?:int, notes?:array<int, string>, error?:string}
     */
    public static function buildPlan(string $csv, int $maxRows = self::MAX_ROWS): array
    {
        $csv = str_replace(["\r\n", "\r"], "\n", $csv);
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        $csv = trim($csv);
        if ($csv === '') {
            return ['ok' => false, 'error' => __('فایل یا متن CSV خالی است.', 'woo-quick-price-editor')];
        }
        $firstLine = strtok($csv, "\n");
        $firstLine = is_string($firstLine) ? $firstLine : '';
        $delimiter = ',';
        $best = 0;
        foreach ([',', ';', "\t"] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $best) {
                $best = $count;
                $delimiter = $candidate;
            }
        }
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return ['ok' => false, 'error' => __('پردازش CSV ناموفق بود.', 'woo-quick-price-editor')];
        }
        fwrite($handle, $csv);
        rewind($handle);
        $header = fgetcsv($handle, 0, $delimiter, '"', '');
        if (!is_array($header)) {
            fclose($handle);
            return ['ok' => false, 'error' => __('سرستون‌های CSV خوانده نشد.', 'woo-quick-price-editor')];
        }
        $aliases = self::columnAliases();
        $map = [];
        foreach ($header as $index => $name) {
            $key = strtolower(trim(preg_replace('/\s+/u', ' ', (string) $name) ?? ''));
            $key = str_replace(['_', ' '], ['', ''], $key);
            $lookup = str_replace(['_', ' '], '', $key);
            foreach ($aliases as $alias => $column) {
                $cleanAlias = str_replace(['_', ' '], '', strtolower($alias));
                if ($lookup === $cleanAlias) {
                    $map[(int) $index] = $column;
                }
            }
        }
        $mapped = array_values($map);
        if (!in_array('regular_price', $mapped, true) && !in_array('sale_price', $mapped, true)) {
            fclose($handle);
            return ['ok' => false, 'error' => __('CSV باید حداقل ستون regular_price یا sale_price (قیمت عادی یا قیمت فروش) داشته باشد.', 'woo-quick-price-editor')];
        }
        if (!in_array('product_id', $mapped, true) && !in_array('variation_id', $mapped, true) && !in_array('sku', $mapped, true)) {
            fclose($handle);
            return ['ok' => false, 'error' => __('CSV باید حداقل یکی از ستون‌های product_id، variation_id یا sku را داشته باشد.', 'woo-quick-price-editor')];
        }

        $decimals = Products::priceDecimals();
        $items = [];
        $notes = [];
        $totalRows = 0;
        $skippedRows = 0;
        $seenFields = [];
        $line = 1;
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if (!is_array($row) || (count($row) === 1 && trim((string) $row[0]) === '')) {
                continue;
            }
            $totalRows++;
            if ($totalRows > $maxRows) {
                $notes[] = sprintf(/* translators: %d: maximum rows. */ __('فقط %d ردیف اول پردازش شد؛ فایل را به بخش‌های کوچک‌تر تقسیم کنید.', 'woo-quick-price-editor'), $maxRows);
                break;
            }
            $data = [];
            foreach ($map as $index => $column) {
                $value = $row[$index] ?? '';
                $data[$column] = is_scalar($value) ? trim((string) $value) : '';
            }
            $result = self::planRow($data, $decimals, $line, $seenFields);
            foreach ($result['items'] as $item) {
                $items[] = $item;
            }
            if ($result['row_note'] !== '') {
                $notes[] = $result['row_note'];
                $skippedRows++;
            }
        }
        fclose($handle);
        if ($totalRows === 0) {
            return ['ok' => false, 'error' => __('هیچ ردیف داده‌ای در CSV پیدا نشد.', 'woo-quick-price-editor')];
        }
        if ($items === [] && $notes === []) {
            return ['ok' => false, 'error' => __('هیچ تغییری برای اعمال پیدا نشد.', 'woo-quick-price-editor')];
        }
        return [
            'ok' => true,
            'items' => $items,
            'total_rows' => $totalRows,
            'skipped_rows' => $skippedRows,
            'notes' => array_slice($notes, 0, 100),
        ];
    }

    /**
     * @param array<string, string> $data
     * @param array<string, bool> $seenFields
     * @return array{items:array<int, array<string, mixed>>, row_note:string}
     */
    private static function planRow(array $data, int $decimals, int $line, array &$seenFields): array
    {
        $prefix = sprintf(/* translators: %d: CSV line number. */ __('خط %d: ', 'woo-quick-price-editor'), $line);
        $resolved = self::resolveTarget($data);
        if (empty($resolved['ok'])) {
            return ['items' => [], 'row_note' => $prefix . (string) ($resolved['error'] ?? '')];
        }
        $productId = (int) $resolved['product_id'];
        $variationId = (int) $resolved['variation_id'];
        $snapshot = Products::snapshotFor($productId, $variationId);
        if ($snapshot === null) {
            return ['items' => [], 'row_note' => $prefix . __('محصول یا تنوع پیدا نشد.', 'woo-quick-price-editor')];
        }
        $label = Products::label($productId, $variationId);
        $proposed = $snapshot;
        $errors = [];
        foreach (['regular_price', 'sale_price'] as $field) {
            if (!array_key_exists($field, $data) || $data[$field] === '') {
                continue;
            }
            $clean = Products::cleanNumberInput($data[$field]);
            $raw = $data[$field];
            if ($clean === '' || !is_numeric($clean)) {
                $errors[] = sprintf(/* translators: 1: field label, 2: raw value. */ __('مقدار %1$s نامعتبر است (%2$s).', 'woo-quick-price-editor'), Pricing::fieldLabel($field), $raw);
                continue;
            }
            $normalized = Pricing::normalizePrice($clean, $decimals);
            if ($normalized === '') {
                $errors[] = sprintf(/* translators: %s: field label. */ __('مقدار %s نامعتبر است.', 'woo-quick-price-editor'), Pricing::fieldLabel($field));
                continue;
            }
            $proposed[$field] = $normalized;
        }
        if ($errors !== []) {
            return ['items' => [], 'row_note' => $prefix . $label . ' — ' . implode(' ', $errors)];
        }
        if ($proposed['sale_price'] !== '' && (float) $proposed['sale_price'] >= (float) $proposed['regular_price'] && (float) $proposed['regular_price'] > 0) {
            return ['items' => [], 'row_note' => $prefix . sprintf(/* translators: %s: product label. */ __('%s: قیمت فروش باید کمتر از قیمت عادی باشد.', 'woo-quick-price-editor'), $label)];
        }
        $changes = [];
        if (!Pricing::sameValue($proposed['regular_price'], $snapshot['regular_price'], $decimals)) {
            $changes['regular_price'] = $proposed['regular_price'];
        }
        if (!Pricing::sameValue($proposed['sale_price'], $snapshot['sale_price'], $decimals)) {
            $changes['sale_price'] = $proposed['sale_price'];
        }
        if ($changes === []) {
            return ['items' => [], 'row_note' => $prefix . sprintf(/* translators: %s: product label. */ __('%s: قیمت تغییری نمی‌کند.', 'woo-quick-price-editor'), $label)];
        }
        $conflict = Operations::conflictForTarget($productId, $variationId, 0, 'import');
        $out = [];
        foreach (['regular_price', 'sale_price'] as $field) {
            if (!isset($changes[$field])) {
                continue;
            }
            $key = $productId . ':' . $variationId . ':' . $field;
            if (isset($seenFields[$key])) {
                return ['items' => [], 'row_note' => $prefix . sprintf(/* translators: %s: product label. */ __('%s: این محصول و فیلد در ردیف قبلی CSV آمده است؛ ردیف تکراری رد شد.', 'woo-quick-price-editor'), $label)];
            }
            $seenFields[$key] = true;
            $before = $snapshot;
            $after = $snapshot;
            $after[$field] = $changes[$field];
            $out[] = [
                'product_id' => $productId,
                'variation_id' => $variationId,
                'field' => $field,
                'before' => $before,
                'after' => $after,
                'item_status' => $conflict === null ? 'pending' : 'conflict',
                'error' => $conflict === null ? '' : $conflict,
            ];
        }
        return ['items' => $out, 'row_note' => ''];
    }

    /**
     * Resolves a CSV row to a concrete simple product or variation target.
     *
     * @param array<string, string> $data
     * @return array{ok:bool, product_id?:int, variation_id?:int, error?:string}
     */
    private static function resolveTarget(array $data): array
    {
        $productId = isset($data['product_id']) && preg_match('/^\d+$/', $data['product_id']) ? (int) $data['product_id'] : 0;
        $variationId = isset($data['variation_id']) && preg_match('/^\d+$/', $data['variation_id']) ? (int) $data['variation_id'] : 0;
        $sku = isset($data['sku']) ? trim($data['sku']) : '';
        if ($productId <= 0 && $variationId <= 0 && $sku !== '') {
            $found = function_exists('wc_get_product_id_by_sku') ? (int) wc_get_product_id_by_sku($sku) : 0;
            if ($found <= 0) {
                return ['ok' => false, 'error' => sprintf(/* translators: %s: SKU. */ __('محصولی با SKU «%s» پیدا نشد.', 'woo-quick-price-editor'), $sku)];
            }
            $product = wc_get_product($found);
            if ($product instanceof \WC_Product && $product->is_type('variation')) {
                return ['ok' => true, 'product_id' => (int) $product->get_parent_id(), 'variation_id' => $found];
            }
            $productId = $found;
        }
        if ($productId <= 0 && $variationId > 0) {
            $variation = wc_get_product($variationId);
            if ($variation instanceof \WC_Product && $variation->is_type('variation')) {
                return ['ok' => true, 'product_id' => (int) $variation->get_parent_id(), 'variation_id' => $variationId];
            }
            return ['ok' => false, 'error' => __('شناسه تنوع معتبر نیست.', 'woo-quick-price-editor')];
        }
        if ($productId <= 0) {
            return ['ok' => false, 'error' => __('ردیف باید product_id، variation_id یا sku معتبر داشته باشد.', 'woo-quick-price-editor')];
        }
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if (!$product instanceof \WC_Product) {
            return ['ok' => false, 'error' => sprintf(/* translators: %d: product ID. */ __('محصول #%d پیدا نشد.', 'woo-quick-price-editor'), $productId)];
        }
        if ($product->is_type('variation')) {
            return ['ok' => true, 'product_id' => (int) $product->get_parent_id(), 'variation_id' => $productId];
        }
        if ($product->is_type('variable')) {
            if ($variationId > 0) {
                return ['ok' => true, 'product_id' => $productId, 'variation_id' => $variationId];
            }
            return ['ok' => false, 'error' => __('محصول متغیر است؛ برای هر تنوع یک ردیف با variation_id یا sku تنوع وارد کنید.', 'woo-quick-price-editor')];
        }
        if (!$product->is_type('simple')) {
            return ['ok' => false, 'error' => __('فقط محصولات ساده و متغیر پشتیبانی می‌شوند.', 'woo-quick-price-editor')];
        }
        return ['ok' => true, 'product_id' => $productId, 'variation_id' => 0];
    }

    /**
     * Builds a CSV of current prices for simple products and variations.
     *
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, truncated:bool}
     */
    public static function exportCurrent(int $cap = 10000): array
    {
        global $wpdb;
        $headers = ['product_id', 'variation_id', 'sku', __('نام محصول', 'woo-quick-price-editor'), 'regular_price', 'sale_price'];
        $rows = [];
        $truncated = false;
        $decimals = Products::priceDecimals();
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_status = 'publish' ORDER BY ID ASC LIMIT %d",
            $cap + 1
        )) ?: [];
        if (count($ids) > $cap) {
            $truncated = true;
            $ids = array_slice($ids, 0, $cap);
        }
        foreach ($ids as $rawId) {
            $product = wc_get_product((int) $rawId);
            if (!$product instanceof \WC_Product || $product->is_type('variable')) {
                continue;
            }
            if (!$product->is_type('simple') && !$product->is_type('variation')) {
                continue;
            }
            $snapshot = Products::snapshot($product, $decimals);
            $rows[] = [
                $product->is_type('variation') ? (int) $product->get_parent_id() : (int) $product->get_id(),
                $product->is_type('variation') ? (int) $product->get_id() : 0,
                (string) $product->get_sku(),
                (string) $product->get_name(),
                $snapshot['regular_price'],
                $snapshot['sale_price'],
            ];
        }
        return ['headers' => $headers, 'rows' => $rows, 'truncated' => $truncated];
    }
}
