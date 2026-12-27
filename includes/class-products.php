<?php
/**
 * WooCommerce product/variation helpers: snapshots, target expansion,
 * filtering and admin search. Never stores or mutates prices on its own.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Products
{
    public const MAX_SELECTION = 2000;
    public const MAX_TARGETS = 20000;
    public const MAX_ATTRIBUTE_TERMS = 500;
    public const FILTER_KEYS = ['search', 'type', 'cat', 'tag', 'brand', 'attr', 'stock', 'min_price', 'max_price'];

    public static function priceDecimals(): int
    {
        $decimals = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
        return max(0, min(8, $decimals));
    }

    /**
     * Normalized price snapshot for a simple product or a single variation.
     *
     * @return array{regular_price:string, sale_price:string, sale_from:string, sale_to:string}
     */
    public static function snapshot(\WC_Product $product, ?int $decimals = null): array
    {
        $decimals = $decimals ?? self::priceDecimals();
        $saleFrom = '';
        $saleTo = '';
        $from = $product->get_date_on_sale_from('edit');
        if ($from instanceof \WC_DateTime) {
            $saleFrom = gmdate('Y-m-d H:i:s', $from->getTimestamp());
        }
        $to = $product->get_date_on_sale_to('edit');
        if ($to instanceof \WC_DateTime) {
            $saleTo = gmdate('Y-m-d H:i:s', $to->getTimestamp());
        }
        return [
            'regular_price' => Pricing::normalizePrice($product->get_regular_price('edit'), $decimals),
            'sale_price' => Pricing::normalizePrice($product->get_sale_price('edit'), $decimals),
            'sale_from' => $saleFrom,
            'sale_to' => $saleTo,
        ];
    }

    public static function load(int $productId, int $variationId = 0): ?\WC_Product
    {
        if ($productId <= 0 || !function_exists('wc_get_product')) {
            return null;
        }
        $id = $variationId > 0 ? $variationId : $productId;
        $product = wc_get_product($id);
        if (!$product instanceof \WC_Product) {
            return null;
        }
        if (get_post_status($product->get_id()) === 'trash') {
            return null;
        }
        if ($variationId > 0) {
            if (!$product->is_type('variation') || (int) $product->get_parent_id() !== $productId) {
                return null;
            }
        } elseif ($product->is_type('variable')) {
            return null;
        } elseif (!$product->is_type('simple')) {
            return null;
        }
        return $product;
    }

    /**
     * @return array{regular_price:string, sale_price:string, sale_from:string, sale_to:string}|null
     */
    public static function snapshotFor(int $productId, int $variationId = 0): ?array
    {
        $product = self::load($productId, $variationId);
        return $product ? self::snapshot($product) : null;
    }

    /**
     * Expands selected product IDs (simple, variable parent or variation) into
     * concrete price targets. Variable parents expand to all their variations.
     *
     * @param array<int, mixed> $ids
     * @return array{targets:array<int, array{product_id:int, variation_id:int}>, skipped:array<int, array{id:int, reason:string}>}
     */
    public static function expandTargets(array $ids): array
    {
        $targets = [];
        $skipped = [];
        $seenTargets = [];
        $seenIds = [];
        $count = 0;
        foreach ($ids as $raw) {
            if (!is_scalar($raw) || !preg_match('/^\d+$/', trim((string) $raw))) {
                continue;
            }
            $id = (int) $raw;
            if ($id <= 0 || isset($seenIds[$id])) {
                continue;
            }
            $seenIds[$id] = true;
            $count++;
            if ($count > self::MAX_SELECTION) {
                break;
            }
            $product = function_exists('wc_get_product') ? wc_get_product($id) : null;
            if (!$product instanceof \WC_Product || get_post_status($id) === 'trash') {
                $skipped[] = ['id' => $id, 'reason' => __('محصول پیدا نشد یا حذف شده است.', 'woo-quick-price-editor')];
                continue;
            }
            if ($product->is_type('variable')) {
                $children = array_map('intval', $product->get_children());
                if ($children === []) {
                    $skipped[] = ['id' => $id, 'reason' => __('محصول متغیر هیچ تنوعی ندارد.', 'woo-quick-price-editor')];
                    continue;
                }
                foreach ($children as $childId) {
                    $child = wc_get_product($childId);
                    if (!$child instanceof \WC_Product || !$child->is_type('variation') || get_post_status($childId) === 'trash') {
                        $skipped[] = ['id' => $childId, 'reason' => __('تنوع محصول معتبر نیست.', 'woo-quick-price-editor')];
                        continue;
                    }
                    $key = $id . ':' . $childId;
                    if (!isset($seenTargets[$key])) {
                        $seenTargets[$key] = true;
                        $targets[] = ['product_id' => $id, 'variation_id' => $childId];
                    }
                }
                continue;
            }
            if ($product->is_type('variation')) {
                $parentId = (int) $product->get_parent_id();
                if ($parentId <= 0) {
                    $skipped[] = ['id' => $id, 'reason' => __('تنوع محصول والد معتبری ندارد.', 'woo-quick-price-editor')];
                    continue;
                }
                $key = $parentId . ':' . $id;
                if (!isset($seenTargets[$key])) {
                    $seenTargets[$key] = true;
                    $targets[] = ['product_id' => $parentId, 'variation_id' => $id];
                }
                continue;
            }
            if ($product->is_type('simple')) {
                $key = $id . ':0';
                if (!isset($seenTargets[$key])) {
                    $seenTargets[$key] = true;
                    $targets[] = ['product_id' => $id, 'variation_id' => 0];
                }
                continue;
            }
            $skipped[] = ['id' => $id, 'reason' => __('فقط محصولات ساده و متغیر پشتیبانی می‌شوند.', 'woo-quick-price-editor')];
        }
        return ['targets' => $targets, 'skipped' => $skipped];
    }

    /**
     * Normalizes product-list filters from a GET/POST request.
     *
     * @param array<string, mixed> $filters
     * @return array{search:string, type:string, cat:int, tag:int, brand:int, attr:string, stock:string, min_price:string, max_price:string}
     */
    public static function normalizeFilters(array $filters): array
    {
        $search = isset($filters['search']) && is_scalar($filters['search']) ? trim(sanitize_text_field((string) $filters['search'])) : '';
        if (function_exists('mb_strlen') && mb_strlen($search) > 100) {
            $search = mb_substr($search, 0, 100, 'UTF-8');
        }
        $type = isset($filters['type']) && is_scalar($filters['type']) ? sanitize_key((string) $filters['type']) : 'all';
        if (!in_array($type, ['all', 'simple', 'variable'], true)) {
            $type = 'all';
        }
        $stock = isset($filters['stock']) && is_scalar($filters['stock']) ? sanitize_key((string) $filters['stock']) : '';
        if (!in_array($stock, ['', 'instock', 'outofstock', 'onbackorder'], true)) {
            $stock = '';
        }
        $attr = isset($filters['attr']) && is_scalar($filters['attr']) ? sanitize_text_field((string) $filters['attr']) : '';
        if ($attr !== '' && !self::parseAttributeFilter($attr)) {
            $attr = '';
        }
        $min = isset($filters['min_price']) && is_scalar($filters['min_price']) ? self::cleanNumberInput((string) $filters['min_price']) : '';
        $max = isset($filters['max_price']) && is_scalar($filters['max_price']) ? self::cleanNumberInput((string) $filters['max_price']) : '';
        return [
            'search' => $search,
            'type' => $type,
            'cat' => isset($filters['cat']) && is_scalar($filters['cat']) ? max(0, (int) $filters['cat']) : 0,
            'tag' => isset($filters['tag']) && is_scalar($filters['tag']) ? max(0, (int) $filters['tag']) : 0,
            'brand' => isset($filters['brand']) && is_scalar($filters['brand']) ? max(0, (int) $filters['brand']) : 0,
            'attr' => $attr,
            'stock' => $stock,
            'min_price' => $min !== '' && is_numeric($min) ? $min : '',
            'max_price' => $max !== '' && is_numeric($max) ? $max : '',
        ];
    }

    /**
     * Reads product-list filter values from a request array.
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public static function filtersFromRequest(array $source): array
    {
        $out = [];
        foreach (self::FILTER_KEYS as $key) {
            if (!isset($source['filter_' . $key]) || !is_scalar($source['filter_' . $key])) {
                continue;
            }
            $value = (string) wp_unslash((string) $source['filter_' . $key]);
            $map = ['search' => 'search', 's' => 'search', 'type' => 'type', 'cat' => 'cat', 'tag' => 'tag', 'brand' => 'brand', 'attr' => 'attr', 'stock' => 'stock', 'min_price' => 'min_price', 'max_price' => 'max_price'];
            if (isset($map[$key])) {
                $out[$map[$key]] = $value;
            }
        }
        return self::normalizeFilters($out);
    }

    /**
     * Parses "taxonomy:term_id" for attribute filters.
     *
     * @return array{taxonomy:string, term:int}|null
     */
    public static function parseAttributeFilter(string $value): ?array
    {
        if (!preg_match('/^(pa_[a-z0-9_-]+):(\d+)$/i', trim($value), $m)) {
            return null;
        }
        $taxonomy = strtolower($m[1]);
        if (!function_exists('taxonomy_exists') || !taxonomy_exists($taxonomy)) {
            return null;
        }
        return ['taxonomy' => $taxonomy, 'term' => (int) $m[2]];
    }

    /**
     * Converts Persian/Arabic digits and removes separators from a numeric input.
     */
    public static function cleanNumberInput(string $value): string
    {
        $value = trim($value);
        $value = strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.', '،' => '',
        ]);
        $value = str_replace(['٬', ' ', "\xc2\xa0"], '', $value);
        $decimalSep = function_exists('wc_get_price_decimal_separator') ? (string) wc_get_price_decimal_separator() : '.';
        $thousandSep = function_exists('wc_get_price_thousand_separator') ? (string) wc_get_price_thousand_separator() : ',';
        if ($decimalSep === ',') {
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);
        } else {
            // A single comma with one or two trailing digits (12,50) is a decimal separator.
            if (preg_match('/^\d+,\d{1,2}$/', $value)) {
                $value = str_replace(',', '.', $value);
            } else {
                $value = str_replace(',', '', $value);
            }
            if ($thousandSep !== '' && $thousandSep !== ',' && $thousandSep !== '.') {
                $value = str_replace($thousandSep, '', $value);
            }
        }
        return trim($value);
    }

    /**
     * @param array{search:string, type:string, cat:int, tag:int, brand:int, attr:string, stock:string, min_price:string, max_price:string} $f
     * @return array<string, mixed>
     */
    private static function buildArgs(array $f, int $limit, int $page, bool $noFoundRows): array
    {
        $args = [
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => $limit,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'DESC',
            'fields' => 'ids',
            'no_found_rows' => $noFoundRows,
        ];
        if ($f['search'] !== '') {
            $postIn = [];
            $skuId = function_exists('wc_get_product_id_by_sku') ? (int) wc_get_product_id_by_sku($f['search']) : 0;
            if ($skuId > 0) {
                $skuProduct = function_exists('wc_get_product') ? wc_get_product($skuId) : null;
                if ($skuProduct instanceof \WC_Product && $skuProduct->is_type('variation')) {
                    $skuParent = (int) $skuProduct->get_parent_id();
                    if ($skuParent > 0) {
                        $postIn[] = $skuParent;
                    }
                } else {
                    $postIn[] = $skuId;
                }
            }
            if (preg_match('/^\d+$/', $f['search'])) {
                $postIn[] = (int) $f['search'];
            }
            $postIn = array_values(array_unique(array_filter($postIn)));
            if ($postIn !== []) {
                $args['post__in'] = $postIn;
            } else {
                $args['s'] = $f['search'];
            }
        }
        $taxQuery = [];
        if ($f['type'] !== 'all') {
            $taxQuery[] = [
                'taxonomy' => 'product_type',
                'field' => 'slug',
                'terms' => [$f['type']],
            ];
        }
        foreach (['cat' => 'product_cat', 'tag' => 'product_tag', 'brand' => 'product_brand'] as $key => $taxonomy) {
            if ($f[$key] > 0 && taxonomy_exists($taxonomy)) {
                $taxQuery[] = [
                    'taxonomy' => $taxonomy,
                    'field' => 'term_id',
                    'terms' => [$f[$key]],
                ];
            }
        }
        $attr = $f['attr'] !== '' ? self::parseAttributeFilter($f['attr']) : null;
        if ($attr !== null) {
            $taxQuery[] = [
                'taxonomy' => $attr['taxonomy'],
                'field' => 'term_id',
                'terms' => [$attr['term']],
            ];
        }
        if ($taxQuery !== []) {
            $args['tax_query'] = $taxQuery;
        }
        $metaQuery = [];
        if ($f['stock'] !== '') {
            $metaQuery[] = [
                'key' => '_stock_status',
                'value' => $f['stock'],
                'compare' => '=',
            ];
        }
        if ($f['min_price'] !== '' || $f['max_price'] !== '') {
            if ($f['min_price'] !== '' && $f['max_price'] !== '') {
                $metaQuery[] = [
                    'key' => '_price',
                    'value' => [(float) $f['min_price'], (float) $f['max_price']],
                    'compare' => 'BETWEEN',
                    'type' => 'DECIMAL(20,6)',
                ];
            } elseif ($f['min_price'] !== '') {
                $metaQuery[] = [
                    'key' => '_price',
                    'value' => (float) $f['min_price'],
                    'compare' => '>=',
                    'type' => 'DECIMAL(20,6)',
                ];
            } else {
                $metaQuery[] = [
                    'key' => '_price',
                    'value' => (float) $f['max_price'],
                    'compare' => '<=',
                    'type' => 'DECIMAL(20,6)',
                ];
            }
        }
        if ($metaQuery !== []) {
            $args['meta_query'] = $metaQuery;
        }
        return $args;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items:array<int, array<string, mixed>>, total:int, pages:int, page:int}
     */
    public static function listForAdmin(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $f = self::normalizeFilters($filters);
        $query = new \WP_Query(self::buildArgs($f, $perPage, $page, false));
        $items = [];
        foreach ((array) $query->posts as $postId) {
            $item = self::adminItem((int) $postId);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        return [
            'items' => $items,
            'total' => (int) $query->found_posts,
            'pages' => (int) $query->max_num_pages,
            'page' => $page,
        ];
    }

    /**
     * Returns product IDs matching the product-list filters, newest first,
     * capped at $limit. Used by the "select all matching filter" option.
     *
     * @param array<string, mixed> $filters
     * @return array<int, int>
     */
    public static function idsForFilters(array $filters, int $limit = 2001): array
    {
        $limit = max(1, min(self::MAX_SELECTION + 1, $limit));
        $f = self::normalizeFilters($filters);
        $query = new \WP_Query(self::buildArgs($f, $limit, 1, true));
        return array_values(array_unique(array_map('intval', (array) $query->posts)));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function adminItem(int $productId): ?array
    {
        $product = wc_get_product($productId);
        if (!$product instanceof \WC_Product) {
            return null;
        }
        $decimals = self::priceDecimals();
        $isVariable = $product->is_type('variable');
        $regular = Pricing::normalizePrice($product->get_regular_price('edit'), $decimals);
        $sale = Pricing::normalizePrice($product->get_sale_price('edit'), $decimals);
        return [
            'id' => $productId,
            'name' => $product->get_name(),
            'sku' => $product->get_sku(),
            'type' => $isVariable ? 'variable' : ($product->is_type('simple') ? 'simple' : $product->get_type()),
            'variations' => $isVariable ? count($product->get_children()) : 0,
            'regular_price' => $regular,
            'sale_price' => $sale,
            'price' => Pricing::normalizePrice($product->get_price('edit'), $decimals),
            'stock' => $product->get_stock_status(),
        ];
    }

    /**
     * Paginated-friendly AJAX search: returns only minimal, non-sensitive fields.
     *
     * @return array<int, array{id:int, title:string, type:string, regular_price:string, sale_price:string, price:string}>
     */
    public static function search(string $term, int $limit = 20): array
    {
        $term = sanitize_text_field($term);
        $limit = max(1, min(50, $limit));
        if ($term === '') {
            return [];
        }
        $ids = [];
        if (preg_match('/^\d+$/', $term)) {
            $ids[] = (int) $term;
        }
        if (function_exists('wc_get_product_id_by_sku')) {
            $bySku = (int) wc_get_product_id_by_sku($term);
            if ($bySku > 0) {
                $skuProduct = function_exists('wc_get_product') ? wc_get_product($bySku) : null;
                if ($skuProduct instanceof \WC_Product && $skuProduct->is_type('variation')) {
                    $ids[] = (int) $skuProduct->get_parent_id();
                } else {
                    $ids[] = $bySku;
                }
            }
        }
        $query = new \WP_Query([
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => $limit,
            'fields' => 'ids',
            's' => $term,
            'orderby' => 'ID',
            'order' => 'DESC',
            'no_found_rows' => true,
        ]);
        $allIds = array_values(array_unique(array_merge($ids, array_map('intval', (array) $query->posts))));
        $allIds = array_slice($allIds, 0, $limit);
        $decimals = self::priceDecimals();
        $items = [];
        foreach ($allIds as $id) {
            $product = wc_get_product($id);
            if (!$product instanceof \WC_Product) {
                continue;
            }
            $items[] = [
                'id' => $id,
                'title' => $product->get_name(),
                'type' => $product->is_type('variable') ? 'variable' : ($product->is_type('simple') ? 'simple' : $product->get_type()),
                'regular_price' => Pricing::normalizePrice($product->get_regular_price('edit'), $decimals),
                'sale_price' => Pricing::normalizePrice($product->get_sale_price('edit'), $decimals),
                'price' => Pricing::normalizePrice($product->get_price('edit'), $decimals),
            ];
        }
        return $items;
    }

    public static function label(int $productId, int $variationId = 0): string
    {
        $product = self::load($productId, $variationId);
        if ($product) {
            return $product->get_name();
        }
        $fallback = $variationId > 0
            /* translators: 1: parent product ID, 2: variation ID. */
            ? sprintf(__('محصول #%1$d / تنوع #%2$d', 'woo-quick-price-editor'), $productId, $variationId)
            /* translators: %d: product ID. */
            : sprintf(__('محصول #%d', 'woo-quick-price-editor'), $productId);
        return $fallback;
    }

    public static function key(int $productId, int $variationId = 0): string
    {
        return $productId . ':' . $variationId;
    }
}
