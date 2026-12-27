<?php
/**
 * Price history persistence, filtering and export helpers.
 *
 * Every change stores the old value, new value, exact UTC time, actor,
 * source, operation reference and optional restore linkage.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class History
{
    public const SOURCES = ['quick', 'bulk', 'import', 'restore'];
    public const FIELDS = ['regular_price', 'sale_price'];
    public const MAX_RESTORE_ROWS = 2000;

    /**
     * @param array<string, mixed> $data
     */
    public static function log(array $data): int
    {
        global $wpdb;
        $field = (string) ($data['field'] ?? 'regular_price');
        if (!in_array($field, self::FIELDS, true)) {
            return 0;
        }
        $source = (string) ($data['source'] ?? 'bulk');
        if (!in_array($source, self::SOURCES, true)) {
            $source = 'bulk';
        }
        $now = Plugin::nowUtc();
        $row = [
            'operation_id' => self::nullableId($data['operation_id'] ?? null),
            'product_id' => max(0, (int) ($data['product_id'] ?? 0)),
            'variation_id' => max(0, (int) ($data['variation_id'] ?? 0)),
            'field' => $field,
            'old_value' => self::cleanValue($data['old_value'] ?? ''),
            'new_value' => self::cleanValue($data['new_value'] ?? ''),
            'changed_at' => self::cleanUtc((string) ($data['changed_at'] ?? $now)) ?? $now,
            'actor_id' => max(0, (int) ($data['actor_id'] ?? 0)),
            'source' => $source,
            'restore_of_id' => self::nullableId($data['restore_of_id'] ?? null),
            'created_at' => $now,
        ];
        if ($row['product_id'] <= 0) {
            return 0;
        }
        $formats = ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s'];
        $inserted = $wpdb->insert(Plugin::table('price_history'), $row, $formats);
        return $inserted ? (int) $wpdb->insert_id : 0;
    }

    /**
     * Returns history row IDs written by one operation, newest first (used by
     * the one-click "restore this operation" flow).
     *
     * @return array<int, int>
     */
    public static function idsForOperation(int $operationId, int $limit = 500): array
    {
        global $wpdb;
        if ($operationId <= 0) {
            return [];
        }
        $limit = max(1, min(self::MAX_RESTORE_ROWS, $limit));
        $table = Plugin::table('price_history');
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT h.id FROM {$table} h WHERE h.operation_id = %d
             AND NOT EXISTS (SELECT 1 FROM {$table} r WHERE r.restore_of_id = h.id)
             ORDER BY h.id DESC LIMIT %d",
            $operationId,
            $limit
        )) ?: [];
        return array_values(array_map('intval', $ids));
    }

    public static function find(int $id): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('price_history') . ' WHERE id = %d',
            $id
        ));
        return $row ?: null;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items:array<int, object>, total:int, pages:int, page:int}
     */
    public static function query(array $filters = [], int $page = 1, int $perPage = 50): array
    {
        global $wpdb;
        $page = max(1, $page);
        $perPage = max(1, min(500, $perPage));
        $table = Plugin::table('price_history');
        $where = [];
        $values = [];

        $productId = isset($filters['product_id']) ? (int) $filters['product_id'] : 0;
        if ($productId > 0) {
            $where[] = '(product_id = %d OR variation_id = %d)';
            $values[] = $productId;
            $values[] = $productId;
        }
        $field = isset($filters['field']) && is_scalar($filters['field']) ? (string) $filters['field'] : '';
        if ($field !== '' && in_array($field, self::FIELDS, true)) {
            $where[] = 'field = %s';
            $values[] = $field;
        }
        $source = isset($filters['source']) && is_scalar($filters['source']) ? (string) $filters['source'] : '';
        if ($source !== '' && in_array($source, self::SOURCES, true)) {
            $where[] = 'source = %s';
            $values[] = $source;
        }
        $actorId = isset($filters['actor_id']) && is_scalar($filters['actor_id']) && $filters['actor_id'] !== '' ? (int) $filters['actor_id'] : -1;
        if ($actorId >= 0) {
            $where[] = 'actor_id = %d';
            $values[] = $actorId;
        }
        $operationId = isset($filters['operation_id']) ? (int) $filters['operation_id'] : 0;
        if ($operationId > 0) {
            $where[] = 'operation_id = %d';
            $values[] = $operationId;
        }
        $dateFrom = isset($filters['date_from']) ? self::cleanUtc((string) $filters['date_from']) : null;
        if ($dateFrom !== null) {
            $where[] = 'changed_at >= %s';
            $values[] = $dateFrom;
        }
        $dateTo = isset($filters['date_to']) ? self::cleanUtc((string) $filters['date_to']) : null;
        if ($dateTo !== null) {
            $where[] = 'changed_at <= %s';
            $values[] = $dateTo;
        }
        $search = isset($filters['search']) && is_scalar($filters['search']) ? sanitize_text_field((string) $filters['search']) : '';
        if ($search !== '') {
            $ids = [];
            if (preg_match('/^\d+$/', $search)) {
                $ids[] = (int) $search;
            } else {
                $skuId = function_exists('wc_get_product_id_by_sku') ? (int) wc_get_product_id_by_sku($search) : 0;
                if ($skuId > 0) {
                    $ids[] = $skuId;
                }
            }
            $nameQuery = new \WP_Query([
                'post_type' => ['product', 'product_variation'],
                'post_status' => 'any',
                'posts_per_page' => 300,
                'fields' => 'ids',
                's' => $search,
                'no_found_rows' => true,
            ]);
            foreach ((array) $nameQuery->posts as $foundId) {
                $ids[] = (int) $foundId;
            }
            $ids = array_values(array_unique(array_filter($ids)));
            if ($ids === []) {
                return ['items' => [], 'total' => 0, 'pages' => 0, 'page' => $page];
            }
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $where[] = "(product_id IN ({$placeholders}) OR variation_id IN ({$placeholders}))";
            foreach ($ids as $id) {
                $values[] = $id;
            }
            foreach ($ids as $id) {
                $values[] = $id;
            }
        }

        $whereSql = $where === [] ? '1=1' : implode(' AND ', $where);
        $countQuery = "SELECT COUNT(*) FROM {$table} WHERE {$whereSql}";
        $total = (int) ($values === []
            ? $wpdb->get_var($countQuery)
            : $wpdb->get_var($wpdb->prepare($countQuery, ...$values)));
        $pages = $perPage > 0 ? (int) ceil($total / $perPage) : 0;
        if ($total === 0) {
            return ['items' => [], 'total' => 0, 'pages' => 0, 'page' => $page];
        }
        $offset = ($page - 1) * $perPage;
        $listQuery = "SELECT * FROM {$table} WHERE {$whereSql} ORDER BY changed_at DESC, id DESC LIMIT %d OFFSET %d";
        $listValues = array_merge($values, [$perPage, $offset]);
        $items = $wpdb->get_results($wpdb->prepare($listQuery, ...$listValues)) ?: [];
        return ['items' => $items, 'total' => $total, 'pages' => $pages, 'page' => $page];
    }

    /**
     * Builds export rows (all matching rows up to a safe cap).
     *
     * @param array<string, mixed> $filters
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, truncated:bool}
     */
    public static function exportData(array $filters, int $cap = 10000): array
    {
        $headers = [
            __('شناسه', 'woo-quick-price-editor'),
            __('زمان (UTC)', 'woo-quick-price-editor'),
            __('زمان فروشگاه', 'woo-quick-price-editor'),
            __('شناسه محصول', 'woo-quick-price-editor'),
            __('شناسه تنوع', 'woo-quick-price-editor'),
            __('نام محصول', 'woo-quick-price-editor'),
            __('فیلد', 'woo-quick-price-editor'),
            __('مقدار قبل', 'woo-quick-price-editor'),
            __('مقدار بعد', 'woo-quick-price-editor'),
            __('منبع', 'woo-quick-price-editor'),
            __('عامل', 'woo-quick-price-editor'),
            __('شناسه عملیات', 'woo-quick-price-editor'),
            __('بازگردانی از', 'woo-quick-price-editor'),
        ];
        $rows = [];
        $page = 1;
        $truncated = false;
        do {
            $result = self::query($filters, $page, 500);
            foreach ($result['items'] as $row) {
                if (count($rows) >= $cap) {
                    $truncated = true;
                    break 2;
                }
                $rows[] = [
                    (int) $row->id,
                    (string) $row->changed_at,
                    self::formatForStore((string) $row->changed_at),
                    (int) $row->product_id,
                    (int) $row->variation_id,
                    Products::label((int) $row->product_id, (int) $row->variation_id),
                    self::fieldLabel((string) $row->field),
                    (string) ($row->old_value ?? ''),
                    (string) ($row->new_value ?? ''),
                    self::sourceLabel((string) $row->source),
                    self::actorLabel((int) $row->actor_id),
                    (int) ($row->operation_id ?? 0),
                    (int) ($row->restore_of_id ?? 0),
                ];
            }
            $page++;
        } while ($page <= $result['pages']);
        return ['headers' => $headers, 'rows' => $rows, 'truncated' => $truncated];
    }

    public static function formatForStore(string $utc): string
    {
        if (function_exists('get_date_from_gmt')) {
            return (string) get_date_from_gmt($utc, 'Y-m-d H:i:s');
        }
        return $utc;
    }

    public static function sourceLabel(string $source): string
    {
        $map = [
            'quick' => __('ویرایش سریع', 'woo-quick-price-editor'),
            'bulk' => __('قیمت‌گذاری گروهی', 'woo-quick-price-editor'),
            'import' => __('ورود CSV', 'woo-quick-price-editor'),
            'restore' => __('بازگردانی', 'woo-quick-price-editor'),
        ];
        return $map[$source] ?? $source;
    }

    public static function fieldLabel(string $field): string
    {
        return Pricing::fieldLabel($field);
    }

    public static function actorLabel(int $actorId): string
    {
        if ($actorId === 0) {
            return __('سیستم / زمان‌بند', 'woo-quick-price-editor');
        }
        $user = function_exists('get_userdata') ? get_userdata($actorId) : false;
        if ($user) {
            return (string) $user->display_name;
        }
        /* translators: %d: user ID. */
        return sprintf(__('کاربر #%d', 'woo-quick-price-editor'), $actorId);
    }

    private static function cleanValue($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = trim((string) $value);
        if (function_exists('wp_strip_all_tags')) {
            $text = wp_strip_all_tags($text);
        }
        return substr($text, 0, 64);
    }

    private static function cleanUtc(string $value): ?string
    {
        $value = trim($value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
            return null;
        }
        return $value;
    }

    private static function nullableId($value): ?int
    {
        if ($value === null || $value === '' || !is_scalar($value)) {
            return null;
        }
        $id = (int) $value;
        return $id > 0 ? $id : null;
    }
}
