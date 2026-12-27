<?php
/**
 * Durable, chunked pricing operation engine: plans, leases, per-product locks,
 * conflict detection, history logging and recovery.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Operations
{
    public const TYPES = ['bulk_price', 'import', 'restore'];
    public const ACTIVE_STATUSES = ['pending', 'running'];
    public const LEASE_SECONDS = 120;
    public const STALE_SECONDS = 180;
    public const DEFAULT_CHUNK = 20;
    public const MAX_APPLY_ATTEMPTS = 5;
    public const ITEM_STATUSES = ['pending', 'applying', 'applied', 'restored', 'skipped', 'conflict', 'failed'];

    /**
     * Builds a complete bulk pricing plan (no writes).
     *
     * @param array<int, mixed> $productIds
     * @param array<string, mixed> $ruleInput
     * @param float|null $maxDecreasePercent Effective decrease cap for the current user, or null.
     * @return array{ok:bool, rule?:array{field:string,mode:string,amount:float}, items?:array<int,array<string,mixed>>, skipped?:array<int,array{id:int,reason:string}>, error?:string}
     */
    public static function buildBulkPlan(array $productIds, array $ruleInput, ?float $maxDecreasePercent = null): array
    {
        $ruleResult = Pricing::normalizeRule($ruleInput);
        if (empty($ruleResult['ok'])) {
            return ['ok' => false, 'error' => (string) ($ruleResult['error'] ?? __('قاعده قیمت‌گذاری نامعتبر است.', 'woo-quick-price-editor'))];
        }
        $rule = $ruleResult['rule'];
        $ids = [];
        foreach ($productIds as $raw) {
            if (is_scalar($raw) && preg_match('/^\d+$/', trim((string) $raw))) {
                $ids[] = (int) $raw;
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['ok' => false, 'error' => __('حداقل یک محصول انتخاب کنید.', 'woo-quick-price-editor')];
        }
        if (count($ids) > Products::MAX_SELECTION) {
            return ['ok' => false, 'error' => __('تعداد محصولات انتخاب‌شده بیش از حد مجاز است.', 'woo-quick-price-editor')];
        }
        $expanded = Products::expandTargets($ids);
        if ($expanded['targets'] === []) {
            return ['ok' => false, 'error' => __('هیچ محصول یا تنوع معتبری برای این عملیات پیدا نشد.', 'woo-quick-price-editor'), 'skipped' => $expanded['skipped']];
        }
        if (count($expanded['targets']) > Products::MAX_TARGETS) {
            return ['ok' => false, 'error' => sprintf(
                /* translators: 1: expanded variation target count, 2: maximum allowed targets. */
                __('تعداد تنوع‌های این انتخاب (%1$d مورد) از سقف مجاز عملیات (%2$d قلم) بیشتر است؛ انتخاب را به چند بخش تقسیم کنید.', 'woo-quick-price-editor'),
                count($expanded['targets']),
                Products::MAX_TARGETS
            ), 'skipped' => $expanded['skipped']];
        }
        $decimals = Products::priceDecimals();
        $items = [];
        foreach ($expanded['targets'] as $target) {
            $productId = (int) $target['product_id'];
            $variationId = (int) $target['variation_id'];
            $snapshot = Products::snapshotFor($productId, $variationId);
            if ($snapshot === null) {
                $items[] = self::planItem($productId, $variationId, $rule['field'], null, null, 'failed', __('محصول یا تنوع پیدا نشد.', 'woo-quick-price-editor'));
                continue;
            }
            $computed = Pricing::computeForSnapshot($snapshot, $rule, $decimals);
            if (empty($computed['ok'])) {
                $items[] = self::planItem($productId, $variationId, $rule['field'], $snapshot, null, 'skipped', (string) ($computed['error'] ?? __('محاسبه قیمت ناموفق بود.', 'woo-quick-price-editor')));
                continue;
            }
            if ($maxDecreasePercent !== null && $maxDecreasePercent > 0
                && Pricing::exceedsDecreaseCap($snapshot[$rule['field']] ?? '', (string) $computed['to'], $maxDecreasePercent, $decimals)) {
                $items[] = self::planItem($productId, $variationId, $rule['field'], $snapshot, null, 'skipped', Admin::capMessage($maxDecreasePercent));
                continue;
            }
            if (empty($computed['changed'])) {
                $items[] = self::planItem($productId, $variationId, $rule['field'], $snapshot, null, 'skipped', __('قیمت تغییر نمی‌کند.', 'woo-quick-price-editor'));
                continue;
            }
            $after = $snapshot;
            $after[$rule['field']] = (string) $computed['to'];
            $conflict = self::conflictForTarget($productId, $variationId, 0, 'bulk_price');
            if ($conflict !== null) {
                $items[] = self::planItem($productId, $variationId, $rule['field'], $snapshot, $after, 'conflict', $conflict);
                continue;
            }
            $items[] = self::planItem($productId, $variationId, $rule['field'], $snapshot, $after, 'pending', '');
        }
        return ['ok' => true, 'rule' => $rule, 'items' => $items, 'skipped' => $expanded['skipped']];
    }

    /**
     * @param array<string, string>|null $before
     * @param array<string, string>|null $after
     * @return array<string, mixed>
     */
    private static function planItem(int $productId, int $variationId, string $field, ?array $before, ?array $after, string $status, string $error): array
    {
        return [
            'product_id' => $productId,
            'variation_id' => $variationId,
            'field' => $field,
            'before' => $before,
            'after' => $after,
            'item_status' => $status,
            'error' => $error,
        ];
    }

    /**
     * Creates a bulk pricing operation from a previewed plan.
     *
     * @param array<string, mixed> $plan
     * @return array{ok:bool, id?:int, error?:string, warning?:string}
     */
    public static function createFromBulkPlan(array $plan, int $userId): array
    {
        if (empty($plan['ok']) || empty($plan['rule']) || !isset($plan['items']) || !is_array($plan['items'])) {
            return ['ok' => false, 'error' => __('پیش‌نمایش معتبر نیست.', 'woo-quick-price-editor')];
        }
        $items = [];
        foreach ($plan['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'product_id' => (int) ($item['product_id'] ?? 0),
                'variation_id' => (int) ($item['variation_id'] ?? 0),
                'field' => (string) ($item['field'] ?? $plan['rule']['field'] ?? 'regular_price'),
                'before' => $item['before'] ?? null,
                'after' => $item['after'] ?? null,
                'item_status' => (string) ($item['item_status'] ?? 'pending'),
                'error' => (string) ($item['error'] ?? ''),
            ];
        }
        return self::createOperation(
            'bulk_price',
            $items,
            ['rule' => $plan['rule'], 'actor_id' => $userId],
            $userId
        );
    }

    /**
     * Creates a CSV import operation from a previewed plan. Each item carries
     * the explicit before/after snapshot; no rule is applied at run time.
     *
     * @param array<string, mixed> $plan
     * @return array{ok:bool, id?:int, error?:string, warning?:string}
     */
    public static function createFromImportPlan(array $plan, int $userId): array
    {
        if (empty($plan['ok']) || !isset($plan['items']) || !is_array($plan['items'])) {
            return ['ok' => false, 'error' => __('پیش‌نمایش ورود CSV معتبر نیست.', 'woo-quick-price-editor')];
        }
        $items = [];
        foreach ($plan['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'product_id' => (int) ($item['product_id'] ?? 0),
                'variation_id' => (int) ($item['variation_id'] ?? 0),
                'field' => (string) ($item['field'] ?? 'regular_price'),
                'before' => $item['before'] ?? null,
                'after' => $item['after'] ?? null,
                'item_status' => (string) ($item['item_status'] ?? 'pending'),
                'error' => (string) ($item['error'] ?? ''),
            ];
        }
        return self::createOperation('import', $items, ['actor_id' => $userId], $userId);
    }

    /**
     * Builds a restore plan for selected history rows (no writes).
     *
     * Empty old sale price restores to "no sale price". When both regular and
     * sale price of one product are restored together, they are validated
     * against the combined planned snapshot so a simultaneous decrease works.
     *
     * @param array<int, mixed> $historyIds
     * @return array{ok:bool, items?:array<int,array<string,mixed>>, notes?:array<int,string>, error?:string}
     */
    public static function buildRestorePlan(array $historyIds): array
    {
        $ids = [];
        foreach ($historyIds as $raw) {
            if (is_scalar($raw) && preg_match('/^\d+$/', trim((string) $raw))) {
                $ids[] = (int) $raw;
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['ok' => false, 'error' => __('حداقل یک ردیف تاریخچه را برای بازگردانی انتخاب کنید.', 'woo-quick-price-editor')];
        }
        if (count($ids) > History::MAX_RESTORE_ROWS) {
            return ['ok' => false, 'error' => sprintf(
                /* translators: %d: maximum restore rows. */
                __('در هر درخواست حداکثر %d ردیف قابل بازگردانی است.', 'woo-quick-price-editor'),
                History::MAX_RESTORE_ROWS
            )];
        }
        $decimals = Products::priceDecimals();
        $terminal = [];
        $pendingGroups = [];
        $notes = [];
        $seen = [];
        foreach ($ids as $id) {
            $row = History::find($id);
            if (!$row) {
                $notes[] = sprintf(
                    /* translators: %d: history row ID. */
                    __('ردیف تاریخچه #%d پیدا نشد.', 'woo-quick-price-editor'),
                    $id
                );
                continue;
            }
            $productId = (int) $row->product_id;
            $variationId = (int) $row->variation_id;
            $field = (string) $row->field;
            if (!in_array($field, History::FIELDS, true)) {
                $notes[] = sprintf(
                    /* translators: %d: history row ID. */
                    __('ردیف #%d فیلد قابل بازگردانی ندارد.', 'woo-quick-price-editor'),
                    $id
                );
                continue;
            }
            $targetKey = $productId . ':' . $variationId;
            $key = $targetKey . ':' . $field;
            if (isset($seen[$key])) {
                $notes[] = sprintf(
                    /* translators: %d: history row ID. */
                    __('ردیف #%d برای همین محصول و فیلد تکراری است؛ فقط یک ردیف قابل انتخاب است.', 'woo-quick-price-editor'),
                    $id
                );
                continue;
            }
            $seen[$key] = true;
            $snapshot = Products::snapshotFor($productId, $variationId);
            $base = [
                'product_id' => $productId,
                'variation_id' => $variationId,
                'field' => $field,
                'restore_of_id' => (int) $row->id,
                'history_id' => (int) $row->id,
            ];
            if ($snapshot === null) {
                $terminal[] = array_merge($base, [
                    'before' => null,
                    'after' => null,
                    'item_status' => 'failed',
                    'error' => __('محصول یا تنوع پیدا نشد.', 'woo-quick-price-editor'),
                ]);
                continue;
            }
            $expected = Pricing::normalizePrice($row->new_value, $decimals);
            $oldRaw = (string) $row->old_value;
            $restoreTo = $oldRaw === '' ? '' : Pricing::normalizePrice($oldRaw, $decimals);
            if ($oldRaw !== '' && $restoreTo === '') {
                $terminal[] = array_merge($base, [
                    'before' => $snapshot,
                    'after' => null,
                    'item_status' => 'skipped',
                    'error' => __('مقدار قبلی برای بازگردانی معتبر نیست.', 'woo-quick-price-editor'),
                ]);
                continue;
            }
            if ($field === 'regular_price' && $restoreTo === '') {
                $terminal[] = array_merge($base, [
                    'before' => $snapshot,
                    'after' => null,
                    'item_status' => 'skipped',
                    'error' => __('مقدار قبلی برای بازگردانی معتبر نیست.', 'woo-quick-price-editor'),
                ]);
                continue;
            }
            if (!Pricing::sameValue($snapshot[$field], $expected, $decimals)) {
                $terminal[] = array_merge($base, [
                    'before' => $snapshot,
                    'after' => null,
                    'item_status' => 'conflict',
                    'error' => __('قیمت فعلی با مقدار ثبت‌شده در تاریخچه متفاوت است؛ برای جلوگیری از حذف تغییرات جدید بازگردانی انجام نمی‌شود.', 'woo-quick-price-editor'),
                ]);
                continue;
            }
            if (Pricing::sameValue($snapshot[$field], $restoreTo, $decimals)) {
                $terminal[] = array_merge($base, [
                    'before' => $snapshot,
                    'after' => $snapshot,
                    'item_status' => 'skipped',
                    'error' => __('قیمت فعلی همان مقدار قبلی است؛ تغییری لازم نیست.', 'woo-quick-price-editor'),
                ]);
                continue;
            }
            $conflict = self::conflictForTarget($productId, $variationId, 0, 'restore');
            if ($conflict !== null) {
                $terminal[] = array_merge($base, [
                    'before' => $snapshot,
                    'after' => null,
                    'item_status' => 'conflict',
                    'error' => $conflict,
                ]);
                continue;
            }
            $before = $snapshot;
            $before[$field] = $expected;
            $after = $snapshot;
            $after[$field] = $restoreTo;
            $pendingGroups[$targetKey][$field] = array_merge($base, [
                'before' => $before,
                'after' => $after,
                'item_status' => 'pending',
                'error' => '',
            ]);
        }
        $pending = [];
        foreach ($pendingGroups as $group) {
            $first = reset($group);
            $currentSnapshot = is_array($first['before'] ?? null) ? $first['before'] : [];
            if (isset($group['regular_price'], $group['sale_price'])) {
                $plannedRegular = (string) $group['regular_price']['after']['regular_price'];
                $plannedSale = (string) $group['sale_price']['after']['sale_price'];
                if ($plannedSale !== '' && (float) $plannedSale >= (float) $plannedRegular) {
                    $group['sale_price']['item_status'] = 'skipped';
                    $group['sale_price']['after'] = null;
                    $group['sale_price']['error'] = __('مقدار قبلی قیمت فروش با قیمت عادی ناسازگار است.', 'woo-quick-price-editor');
                    $currentSale = (string) ($currentSnapshot['sale_price'] ?? '');
                    if ($currentSale !== '' && (float) $currentSale >= (float) $plannedRegular) {
                        $group['regular_price']['item_status'] = 'skipped';
                        $group['regular_price']['after'] = null;
                        $group['regular_price']['error'] = __('قیمت فروش فعلی با قیمت عادی جدید سازگار نیست.', 'woo-quick-price-editor');
                    }
                }
            } elseif (isset($group['sale_price'])) {
                $plannedRegular = (string) ($currentSnapshot['regular_price'] ?? '');
                $plannedSale = (string) $group['sale_price']['after']['sale_price'];
                if ($plannedSale !== '' && ($plannedRegular === '' || (float) $plannedSale >= (float) $plannedRegular)) {
                    $group['sale_price']['item_status'] = 'skipped';
                    $group['sale_price']['after'] = null;
                    $group['sale_price']['error'] = __('مقدار قبلی قیمت فروش با قیمت عادی فعلی سازگار نیست.', 'woo-quick-price-editor');
                }
            } elseif (isset($group['regular_price'])) {
                $currentSale = (string) ($currentSnapshot['sale_price'] ?? '');
                $plannedRegular = (string) $group['regular_price']['after']['regular_price'];
                if ($currentSale !== '' && $plannedRegular !== '' && (float) $currentSale >= (float) $plannedRegular) {
                    $group['regular_price']['item_status'] = 'skipped';
                    $group['regular_price']['after'] = null;
                    $group['regular_price']['error'] = __('قیمت فروش فعلی با قیمت عادی جدید سازگار نیست.', 'woo-quick-price-editor');
                }
            }
            if (isset($group['regular_price'])) {
                $pending[] = $group['regular_price'];
            }
            if (isset($group['sale_price'])) {
                $pending[] = $group['sale_price'];
            }
        }
        $items = array_merge($pending, $terminal);
        if ($items === []) {
            return ['ok' => false, 'error' => __('هیچ ردیف قابل بازگردانی پیدا نشد.', 'woo-quick-price-editor'), 'notes' => $notes];
        }
        return ['ok' => true, 'items' => $items, 'notes' => $notes];
    }

    /**
     * Creates a restore operation from a previewed plan.
     *
     * @param array<string, mixed> $plan
     * @return array{ok:bool, id?:int, error?:string, warning?:string}
     */
    public static function createFromRestorePlan(array $plan, int $userId): array
    {
        if (empty($plan['ok']) || !isset($plan['items']) || !is_array($plan['items'])) {
            return ['ok' => false, 'error' => __('پیش‌نمایش بازگردانی معتبر نیست.', 'woo-quick-price-editor')];
        }
        $items = [];
        foreach ($plan['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'product_id' => (int) ($item['product_id'] ?? 0),
                'variation_id' => (int) ($item['variation_id'] ?? 0),
                'field' => (string) ($item['field'] ?? 'regular_price'),
                'before' => $item['before'] ?? null,
                'after' => $item['after'] ?? null,
                'item_status' => (string) ($item['item_status'] ?? 'pending'),
                'error' => (string) ($item['error'] ?? ''),
                'restore_of_id' => isset($item['restore_of_id']) ? (int) $item['restore_of_id'] : null,
            ];
        }
        return self::createOperation(
            'restore',
            $items,
            ['actor_id' => $userId],
            $userId
        );
    }

    /**
     * Checks if a product/variation is blocked by another active operation.
     * another active operation.
     */
    public static function conflictForTarget(int $productId, int $variationId, int $excludeOperationId = 0, string $context = 'bulk_price'): ?string
    {
        global $wpdb;
        $opItems = Plugin::table('operation_items');
        $operations = Plugin::table('operations');
        $sql = "SELECT o.id FROM {$opItems} oi INNER JOIN {$operations} o ON o.id = oi.operation_id
                WHERE oi.product_id = %d AND oi.variation_id = %d AND oi.item_status IN ('pending','applying')
                AND o.status IN ('pending','running') AND o.id <> %d
                AND o.type IN ('bulk_price','import','restore')
                ORDER BY o.id DESC LIMIT 1";
        $params = [$productId, $variationId, $excludeOperationId];
        $activeOp = (int) ($wpdb->get_var($wpdb->prepare($sql, ...$params)) ?: 0);
        if ($activeOp > 0) {
            return sprintf(
                /* translators: %d: operation ID. */
                __('عملیات فعال #%d روی همین محصول در حال اجراست؛ برای جلوگیری از تداخل، تغییر انجام نشد.', 'woo-quick-price-editor'),
                $activeOp
            );
        }
        return null;
    }

    /**
     * Inserts an operation and its items. Returns immediately if the scheduler
     * is unavailable for operations that still have pending work.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $params
     * @return array{ok:bool, id?:int, error?:string, warning?:string}
     */
    public static function createOperation(string $type, array $items, array $params, int $userId, ?string $legacyId = null): array
    {
        global $wpdb;
        if (!in_array($type, self::TYPES, true)) {
            return ['ok' => false, 'error' => __('نوع عملیات معتبر نیست.', 'woo-quick-price-editor')];
        }
        if ($items === []) {
            return ['ok' => false, 'error' => __('هیچ موردی برای این عملیات وجود ندارد.', 'woo-quick-price-editor')];
        }
        $prepared = [];
        $seen = [];
        $pending = 0;
        $terminal = 0;
        $failed = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $productId = (int) ($item['product_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $variationId = max(0, (int) ($item['variation_id'] ?? 0));
            $field = (string) ($item['field'] ?? 'regular_price');
            if (!in_array($field, History::FIELDS, true)) {
                continue;
            }
            $key = $productId . ':' . $variationId . ':' . $field;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $status = (string) ($item['item_status'] ?? 'pending');
            if (!in_array($status, ['pending', 'skipped', 'conflict', 'failed'], true)) {
                $status = 'pending';
            }
            $before = isset($item['before']) && is_array($item['before']) ? $item['before'] : null;
            $after = isset($item['after']) && is_array($item['after']) ? $item['after'] : null;
            $error = self::cleanError((string) ($item['error'] ?? ''));
            if ($status === 'pending' && ($before === null || $after === null)) {
                $status = 'failed';
                $error = __('اطلاعات قبل/بعد این مورد ناقص است.', 'woo-quick-price-editor');
            }
            if ($status === 'pending') {
                $pending++;
            } else {
                $terminal++;
                if ($status === 'conflict' || $status === 'failed') {
                    $failed++;
                }
            }
            $prepared[] = [
                'product_id' => $productId,
                'variation_id' => $variationId,
                'field' => $field,
                'before_json' => $before !== null ? wp_json_encode($before) : null,
                'after_json' => $after !== null ? wp_json_encode($after) : null,
                'item_status' => $status,
                'error' => $error !== '' ? $error : null,
                'restore_of_id' => isset($item['restore_of_id']) && (int) $item['restore_of_id'] > 0 ? (int) $item['restore_of_id'] : null,
                'legacy_id' => isset($item['legacy_id']) && $item['legacy_id'] !== '' ? substr((string) $item['legacy_id'], 0, 64) : null,
            ];
        }
        if ($prepared === []) {
            return ['ok' => false, 'error' => __('هیچ مورد معتبری برای این عملیات پیدا نشد.', 'woo-quick-price-editor')];
        }
        if ($pending > 0 && !Plugin::asAvailable()) {
            return ['ok' => false, 'error' => __('زمان‌بند Action Scheduler در دسترس نیست؛ برای جلوگیری از پردازش سنگین در درخواست عادی، عملیات ایجاد نشد.', 'woo-quick-price-editor')];
        }
        $now = Plugin::nowUtc();
        $operations = Plugin::table('operations');
        $opParams = $params;
        if (!isset($opParams['actor_id'])) {
            $opParams['actor_id'] = $userId;
        }
        $inserted = $wpdb->insert(
            $operations,
            [
                'type' => $type,
                'status' => $pending > 0 ? 'pending' : 'completed',
                'params_json' => wp_json_encode($opParams),
                'cursor' => 0,
                'total' => count($prepared),
                'processed' => $terminal,
                'failed' => $failed,
                'lease_owner' => '',
                'lease_expires_at' => null,
                'scheduled_at' => $now,
                'started_at' => null,
                'finished_at' => null,
                'error' => null,
                'created_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
                'legacy_id' => $legacyId,
            ],
            ['%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
        );
        if (!$inserted) {
            return ['ok' => false, 'error' => __('ثبت عملیات در پایگاه‌داده ناموفق بود.', 'woo-quick-price-editor')];
        }
        $operationId = (int) $wpdb->insert_id;
        $itemsTable = Plugin::table('operation_items');
        $insertError = '';
        foreach ($prepared as $row) {
            $itemInserted = $wpdb->insert(
                $itemsTable,
                [
                    'operation_id' => $operationId,
                    'product_id' => $row['product_id'],
                    'variation_id' => $row['variation_id'],
                    'field' => $row['field'],
                    'before_json' => $row['before_json'],
                    'after_json' => $row['after_json'],
                    'item_status' => $row['item_status'],
                    'error' => $row['error'],
                    'restore_of_id' => $row['restore_of_id'],
                    'applied_at' => null,
                    'restored_at' => null,
                    'legacy_id' => $row['legacy_id'],
                ],
                ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
            );
            if ($itemInserted === false) {
                $insertError = self::cleanError((string) $wpdb->last_error);
                break;
            }
        }
        if ($insertError !== '') {
            // Never leave a half-created operation behind; clean up what was inserted.
            $wpdb->delete($itemsTable, ['operation_id' => $operationId], ['%d']);
            $wpdb->delete($operations, ['id' => $operationId], ['%d']);
            return ['ok' => false, 'error' => __('ثبت موارد عملیات در پایگاه‌داده ناموفق بود؛ هیچ عملیاتی ایجاد نشد.', 'woo-quick-price-editor')];
        }
        Events::log(
            'operation_created',
            sprintf(
                /* translators: 1: operation type, 2: item count, 3: pending count. */
                __('عملیات %1$s با %2$d مورد ایجاد شد (%3$d مورد در انتظار اجرا).', 'woo-quick-price-editor'),
                $type,
                count($prepared),
                $pending
            ),
            ['type' => $type, 'total' => count($prepared), 'pending' => $pending],
            $operationId
        );
        if ($pending === 0) {
            self::finalizeOperation($operationId);
            return ['ok' => true, 'id' => $operationId];
        }
        Install::ensureRecurringScheduled();
        self::scheduleOperation($operationId);
        return ['ok' => true, 'id' => $operationId];
    }

    public static function scheduleOperation(int $operationId): bool
    {
        if (!Plugin::asAvailable()) {
            Events::log('scheduler_missing', __('زمان‌بند Action Scheduler در دسترس نیست.', 'woo-quick-price-editor'), [], $operationId, 'error');
            return false;
        }
        if (as_has_scheduled_action('wcqpe_process_operation', [$operationId], 'wcqpe')) {
            return true;
        }
        $result = as_enqueue_async_action('wcqpe_process_operation', [$operationId], 'wcqpe');
        if (!$result) {
            Events::log('scheduler_enqueue_failed', __('ثبت اکشن پردازش عملیات در زمان‌بند ناموفق بود؛ بازیابی خودکار تلاش خواهد کرد.', 'woo-quick-price-editor'), [], $operationId, 'warning');
            return false;
        }
        return true;
    }

    public static function scheduleNextChunk(int $operationId): void
    {
        if (!Plugin::asAvailable()) {
            return;
        }
        as_schedule_single_action(time() + 1, 'wcqpe_process_operation', [$operationId], 'wcqpe');
    }

    /**
     * Action Scheduler callback for `wcqpe_process_operation`.
     */
    public static function handleAction($operationId = 0): void
    {
        $id = is_array($operationId) ? (int) ($operationId[0] ?? 0) : (int) $operationId;
        if ($id <= 0) {
            return;
        }
        self::processChunk($id);
    }

    /**
     * Processes one bounded chunk of an operation with lease protection.
     *
     * @return array{ok:bool, acquired:bool, processed:int, remaining:int, status?:string, error?:string}
     */
    public static function processChunk(int $operationId, string $owner = '', int $chunkSize = 0): array
    {
        global $wpdb;
        if ($operationId <= 0) {
            return ['ok' => false, 'acquired' => false, 'processed' => 0, 'remaining' => 0, 'error' => 'invalid_operation'];
        }
        if ($owner === '') {
            $owner = 'wcqpe-' . substr(md5(uniqid('', true) . (string) getmypid()), 0, 20);
        }
        $owner = substr($owner, 0, 64);
        $operations = Plugin::table('operations');
        $now = Plugin::nowUtc();
        $expires = gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS);

        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE {$operations}
             SET status = 'running', lease_owner = %s, lease_expires_at = %s,
                 started_at = COALESCE(started_at, %s), updated_at = %s
             WHERE id = %d AND status IN ('pending','running')
               AND (lease_expires_at IS NULL OR lease_expires_at < %s OR lease_owner = %s)",
            $owner,
            $expires,
            $now,
            $now,
            $operationId,
            $now,
            $owner
        ));
        if (!$claimed) {
            $row = self::get($operationId);
            return [
                'ok' => $row !== null,
                'acquired' => false,
                'processed' => 0,
                'remaining' => self::pendingCount($operationId),
                'status' => $row ? (string) $row->status : 'missing',
            ];
        }
        $operation = self::get($operationId);
        if (!$operation) {
            return ['ok' => false, 'acquired' => true, 'processed' => 0, 'remaining' => 0, 'error' => 'missing'];
        }
        if (!in_array((string) $operation->status, ['pending', 'running'], true)) {
            self::releaseLease($operationId, $owner);
            return ['ok' => true, 'acquired' => true, 'processed' => 0, 'remaining' => 0, 'status' => (string) $operation->status];
        }

        $limit = $chunkSize > 0 ? $chunkSize : self::DEFAULT_CHUNK;
        $limit = (int) apply_filters('wcqpe_operation_chunk_size', $limit, $operationId, $operation);
        $limit = max(1, min(100, $limit));
        $itemsTable = Plugin::table('operation_items');

        // Complete or reset items whose previous process died between saving the price and writing history.
        $reconciled = self::reconcileApplying($operation, $limit);

        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$itemsTable}
             WHERE operation_id = %d AND item_status = 'pending' AND id > %d
             ORDER BY id ASC LIMIT %d",
            $operationId,
            (int) $operation->cursor,
            $limit
        )) ?: [];

        $processedCount = 0;
        $lastCursor = (int) $operation->cursor;
        $deferred = false;
        foreach ($items as $item) {
            $result = self::processItem($operation, $item);
            if (($result['status'] ?? '') === 'defer') {
                $deferred = true;
                break;
            }
            $processedCount++;
            $lastCursor = (int) $item->id;
        }
        if ($processedCount > 0 || $reconciled > 0) {
            $counts = self::counts($operationId);
            $wpdb->update(
                $operations,
                [
                    'cursor' => $lastCursor,
                    'processed' => (int) $counts['total'] - (int) ($counts['pending'] ?? 0),
                    'failed' => (int) ($counts['failed'] ?? 0) + (int) ($counts['conflict'] ?? 0),
                    'updated_at' => Plugin::nowUtc(),
                ],
                ['id' => $operationId],
                ['%d', '%d', '%d', '%s'],
                ['%d']
            );
        }

        self::releaseLease($operationId, $owner);
        $remaining = self::pendingCount($operationId);
        if ($remaining === 0) {
            self::finalizeOperation($operationId);
            $final = self::get($operationId);
            return [
                'ok' => true,
                'acquired' => true,
                'processed' => $processedCount,
                'remaining' => 0,
                'status' => $final ? (string) $final->status : '',
            ];
        }
        if ($processedCount > 0 || $reconciled > 0 || $deferred) {
            self::scheduleNextChunk($operationId);
        }
        return [
            'ok' => true,
            'acquired' => true,
            'processed' => $processedCount,
            'remaining' => $remaining,
            'status' => 'running',
        ];
    }

    private static function releaseLease(int $operationId, string $owner): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . Plugin::table('operations') . " SET lease_owner = '', lease_expires_at = NULL, updated_at = %s WHERE id = %d AND lease_owner = %s",
            Plugin::nowUtc(),
            $operationId,
            $owner
        ));
    }

    /**
     * @return array<string, int>
     */
    public static function counts(int $operationId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT item_status, COUNT(*) AS total FROM ' . Plugin::table('operation_items') . ' WHERE operation_id = %d GROUP BY item_status',
            $operationId
        )) ?: [];
        $counts = ['pending' => 0, 'applied' => 0, 'restored' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $status = (string) $row->item_status;
            if ($status === 'applying') {
                $counts['pending'] += (int) $row->total;
            } elseif (isset($counts[$status])) {
                $counts[$status] = (int) $row->total;
            }
        }
        $counts['total'] = array_sum($counts);
        return $counts;
    }

    public static function pendingCount(int $operationId): int
    {
        global $wpdb;
        return (int) ($wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . Plugin::table('operation_items') . " WHERE operation_id = %d AND item_status IN ('pending','applying')",
            $operationId
        )) ?: 0);
    }

    /**
     * Resolves items left in `applying` state by an interrupted process: if the
     * live price already equals the target, the missing history row is written;
     * if the price still equals the before value, the item goes back to pending.
     *
     * @param object $operation
     */
    private static function reconcileApplying(object $operation, int $limit): int
    {
        global $wpdb;
        $operationId = (int) $operation->id;
        $type = (string) $operation->type;
        $params = self::decodeParams((string) ($operation->params_json ?? ''));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : (int) $operation->created_by;
        $itemsTable = Plugin::table('operation_items');
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$itemsTable} WHERE operation_id = %d AND item_status = 'applying' ORDER BY id ASC LIMIT %d",
            $operationId,
            $limit
        )) ?: [];
        $resolved = 0;
        foreach ($items as $item) {
            $productId = (int) $item->product_id;
            $variationId = (int) $item->variation_id;
            $field = (string) $item->field;
            $lockName = 'wcqpe_' . substr(md5('lock|' . $productId . '|' . $variationId), 0, 40);
            $locked = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 5));
            if ($locked !== '1') {
                continue;
            }
            try {
                $decimals = Products::priceDecimals();
                $before = self::decodeSnapshot($item->before_json ?? null);
                $after = self::decodeSnapshot($item->after_json ?? null);
                $product = Products::load($productId, $variationId);
                if ($before === null || $after === null || !$product instanceof \WC_Product) {
                    self::finishItem($operation, $item, 'failed', __('محصول یا اطلاعات این مورد پس از قطع اجرا در دسترس نیست.', 'woo-quick-price-editor'));
                    $resolved++;
                    continue;
                }
                $current = Products::snapshot($product, $decimals);
                $expected = (string) ($before[$field] ?? '');
                $rawTarget = (string) ($after[$field] ?? '');
                $target = ($field === 'sale_price' && $rawTarget === '') ? '' : Pricing::normalizePrice($rawTarget, $decimals);
                if ($field !== 'sale_price' && $target === '') {
                    self::finishItem($operation, $item, 'failed', __('مقدار مقصد برای این فیلد معتبر نیست.', 'woo-quick-price-editor'));
                    $resolved++;
                    continue;
                }
                $currentValue = (string) ($current[$field] ?? '');
                if (Pricing::sameValue($currentValue, $target, $decimals)) {
                    // The price reached the target before the crash; make sure history exists.
                    $historyTable = Plugin::table('price_history');
                    $exists = (int) $wpdb->get_var($wpdb->prepare(
                        "SELECT id FROM {$historyTable} WHERE operation_id = %d AND product_id = %d AND variation_id = %d AND field = %s AND new_value = %s LIMIT 1",
                        $operationId,
                        $productId,
                        $variationId,
                        $field,
                        $target
                    ));
                    if ($exists <= 0) {
                        $historyData = [
                            'operation_id' => $operationId,
                            'product_id' => $productId,
                            'variation_id' => $variationId,
                            'field' => $field,
                            'old_value' => $expected !== '' ? Pricing::normalizePrice($expected, $decimals) : '',
                            'new_value' => $target,
                            'changed_at' => Plugin::nowUtc(),
                            'actor_id' => $actorId,
                            'source' => self::sourceForType($type),
                        ];
                        if ($type === 'restore' && isset($item->restore_of_id) && (int) $item->restore_of_id > 0) {
                            $historyData['restore_of_id'] = (int) $item->restore_of_id;
                        }
                        $historyId = History::log($historyData);
                        if ($historyId <= 0) {
                            if ((int) ($item->attempts ?? 0) >= self::MAX_APPLY_ATTEMPTS) {
                                self::finishItem($operation, $item, 'failed', __('ثبت تاریخچه قیمت پس از چند تلاش ناموفق بود؛ تغییر قیمت ذخیره شده و نیازمند بررسی است.', 'woo-quick-price-editor'));
                            }
                            $resolved++;
                            continue;
                        }
                    }
                    $status = $type === 'restore' ? 'restored' : 'applied';
                    self::finishItem($operation, $item, $status, '');
                    $resolved++;
                    continue;
                }
                if (Pricing::sameValue($currentValue, $expected, $decimals)) {
                    // Price was never saved; let normal processing retry it (bounded by attempts).
                    if ((int) ($item->attempts ?? 0) >= self::MAX_APPLY_ATTEMPTS) {
                        self::finishItem($operation, $item, 'failed', __('این مورد پس از چند تلاش مکرر پردازش را قطع کرد؛ برای بررسی کنار گذاشته شد.', 'woo-quick-price-editor'));
                    } else {
                        $wpdb->update($itemsTable, ['item_status' => 'pending', 'error' => null], ['id' => (int) $item->id, 'operation_id' => $operationId], ['%s', '%s'], ['%d', '%d']);
                        $wpdb->query($wpdb->prepare(
                            'UPDATE ' . Plugin::table('operations') . ' SET cursor = LEAST(cursor, %d) WHERE id = %d',
                            max(0, (int) $item->id - 1),
                            $operationId
                        ));
                    }
                    $resolved++;
                    continue;
                }
                self::finishItem($operation, $item, 'conflict', __('قیمت این مورد پس از قطع اجرا تغییر کرده و با مقدار قبل یا مقصد یکسان نیست؛ برای جلوگیری از بازنویسی اعمال نشد.', 'woo-quick-price-editor'));
                $resolved++;
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
            }
        }
        return $resolved;
    }

    private static function sourceForType(string $type): string
    {
        return match ($type) {
            'bulk_price' => 'bulk',
            'import' => 'import',
            'restore' => 'restore',
            default => 'bulk',
        };
    }

    /**
     * Processes one item inside a short MySQL lock.
     *
     * @param object $operation
     * @param object $item
     * @return array{status:string, error?:string}
     */
    private static function processItem(object $operation, object $item): array
    {
        global $wpdb;
        $operationId = (int) $operation->id;
        $itemId = (int) $item->id;
        $productId = (int) $item->product_id;
        $variationId = (int) $item->variation_id;
        $field = (string) $item->field;
        $type = (string) $operation->type;
        $params = self::decodeParams((string) ($operation->params_json ?? ''));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : (int) $operation->created_by;

        $lockName = 'wcqpe_' . substr(md5('lock|' . $productId . '|' . $variationId), 0, 40);
        $locked = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 5));
        if ($locked !== '1') {
            return ['status' => 'defer'];
        }
        try {
            $before = self::decodeSnapshot($item->before_json ?? null);
            $after = self::decodeSnapshot($item->after_json ?? null);
            if ($before === null || $after === null) {
                return self::finishItem($operation, $item, 'failed', __('اطلاعات قبل/بعد این مورد ناقص است.', 'woo-quick-price-editor'));
            }
            $product = Products::load($productId, $variationId);
            if (!$product instanceof \WC_Product) {
                return self::finishItem($operation, $item, 'failed', __('محصول یا تنوع پیدا نشد یا حذف شده است.', 'woo-quick-price-editor'));
            }
            $decimals = Products::priceDecimals();
            $current = Products::snapshot($product, $decimals);
            $expected = $before[$field] ?? '';
            $rawTarget = $after[$field] ?? '';
            $clearSale = $field === 'sale_price' && $rawTarget === '';
            if (!$clearSale && ($rawTarget === '' || Pricing::normalizePrice($rawTarget, $decimals) === '')) {
                return self::finishItem($operation, $item, 'failed', __('مقدار مقصد برای این فیلد معتبر نیست.', 'woo-quick-price-editor'));
            }
            $target = $clearSale ? '' : Pricing::normalizePrice($rawTarget, $decimals);
            if (!Pricing::sameValue($current[$field] ?? '', $expected, $decimals)) {
                return self::finishItem($operation, $item, 'conflict', __('قیمت فعلی از زمان ثبت تغییر کرده است؛ برای جلوگیری از حذف تغییرات جدید اعمال نشد.', 'woo-quick-price-editor'));
            }
            if (Pricing::sameValue($current[$field] ?? '', $target, $decimals)) {
                return self::finishItem($operation, $item, 'skipped', __('قیمت از قبل برابر مقدار مقصد است؛ تغییری لازم نیست.', 'woo-quick-price-editor'));
            }
            if ($field === 'sale_price' && $target !== '') {
                $regular = (string) ($current['regular_price'] ?? '');
                if ($regular === '' || (float) $target >= (float) $regular) {
                    return self::finishItem($operation, $item, 'skipped', __('قیمت فروش باید کمتر از قیمت عادی باشد.', 'woo-quick-price-editor'));
                }
            }
            if ($field === 'regular_price' && $target !== '') {
                $sale = (string) ($current['sale_price'] ?? '');
                if ($sale !== '' && (float) $sale >= (float) $target) {
                    return self::finishItem($operation, $item, 'skipped', __('قیمت فروش فعلی با قیمت عادی جدید سازگار نیست.', 'woo-quick-price-editor'));
                }
            }
            if ((int) ($item->attempts ?? 0) >= self::MAX_APPLY_ATTEMPTS) {
                return self::finishItem($operation, $item, 'failed', __('این مورد پس از چند تلاش مکرر پردازش را قطع کرد؛ برای بررسی کنار گذاشته شد.', 'woo-quick-price-editor'));
            }
            // Mark as applying before touching the product so a crash can be reconciled.
            $itemsTable = Plugin::table('operation_items');
            $marked = $wpdb->update(
                $itemsTable,
                ['item_status' => 'applying', 'attempts' => (int) ($item->attempts ?? 0) + 1, 'error' => null],
                ['id' => $itemId, 'operation_id' => $operationId, 'item_status' => 'pending'],
                ['%s', '%d', '%s'],
                ['%d', '%d', '%s']
            );
            if (!$marked) {
                return ['status' => 'defer'];
            }
            try {
                if ($field === 'regular_price') {
                    $product->set_regular_price($target);
                } else {
                    $product->set_sale_price($target);
                }
                $product->save();
            } catch (\Throwable $error) {
                return self::finishItem($operation, $item, 'failed', self::cleanError($error->getMessage()));
            }

            $oldValue = (string) ($current[$field] ?? '');
            $historyData = [
                'operation_id' => $operationId,
                'product_id' => $productId,
                'variation_id' => $variationId,
                'field' => $field,
                'old_value' => $oldValue,
                'new_value' => $target,
                'changed_at' => Plugin::nowUtc(),
                'actor_id' => $actorId,
                'source' => self::sourceForType($type),
            ];
            if ($type === 'restore' && isset($item->restore_of_id) && (int) $item->restore_of_id > 0) {
                $historyData['restore_of_id'] = (int) $item->restore_of_id;
            }
            $historyId = History::log($historyData);
            if ($historyId <= 0) {
                // Keep the item in `applying`; the next chunk/recovery completes the history row.
                $wpdb->update($itemsTable, ['error' => __('ثبت تاریخچه قیمت ناموفق بود؛ در اجرای بعدی دوباره بررسی می‌شود.', 'woo-quick-price-editor')], ['id' => $itemId, 'operation_id' => $operationId], ['%s'], ['%d', '%d']);
                return ['status' => 'applying', 'error' => 'history_failed'];
            }
            $resultStatus = $type === 'restore' ? 'restored' : 'applied';
            return self::finishItem($operation, $item, $resultStatus, '');
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        }
    }

    private static function finishItem(object $operation, object $item, string $status, string $error): array
    {
        global $wpdb;
        $now = Plugin::nowUtc();
        $operationId = (int) $operation->id;
        $itemId = (int) $item->id;
        $cleanError = self::cleanError($error);
        $data = [
            'item_status' => $status,
            'error' => $cleanError !== '' ? $cleanError : null,
        ];
        $formats = ['%s', '%s'];
        if ($status === 'restored') {
            $data['restored_at'] = $now;
            $formats[] = '%s';
            $data['applied_at'] = $now;
            $formats[] = '%s';
        } elseif ($status === 'applied') {
            $data['applied_at'] = $now;
            $formats[] = '%s';
        }
        $wpdb->update(
            Plugin::table('operation_items'),
            $data,
            ['id' => $itemId, 'operation_id' => $operationId],
            $formats,
            ['%d', '%d']
        );
        return ['status' => $status, 'error' => $cleanError];
    }

    /**
     * Cancels an active or paused operation: pending items are skipped and no
     * further chunks are processed.
     */
    public static function cancel(int $operationId): bool
    {
        global $wpdb;
        $operation = self::get($operationId);
        if (!$operation || !in_array((string) $operation->status, ['pending', 'running', 'paused'], true)) {
            return false;
        }
        $now = Plugin::nowUtc();
        $operations = Plugin::table('operations');
        $items = Plugin::table('operation_items');
        $updated = $wpdb->update(
            $operations,
            ['status' => 'canceled', 'finished_at' => $now, 'lease_owner' => '', 'lease_expires_at' => null, 'updated_at' => $now, 'error' => __('عملیات توسط کاربر لغو شد.', 'woo-quick-price-editor')],
            ['id' => $operationId],
            ['%s', '%s', '%s', '%s', '%s', '%s'],
            ['%d']
        );
        if (!$updated) {
            return false;
        }
        $wpdb->update(
            $items,
            ['item_status' => 'skipped', 'error' => __('عملیات لغو شد؛ این مورد اعمال نشد.', 'woo-quick-price-editor')],
            ['operation_id' => $operationId, 'item_status' => 'pending'],
            ['%s', '%s'],
            ['%d', '%s']
        );
        $wpdb->update(
            $items,
            ['item_status' => 'skipped', 'error' => __('عملیات هنگام اعمال لغو شد؛ قیمت این مورد باید بررسی شود.', 'woo-quick-price-editor')],
            ['operation_id' => $operationId, 'item_status' => 'applying'],
            ['%s', '%s'],
            ['%d', '%s']
        );
        $counts = self::counts($operationId);
        $wpdb->update(
            $operations,
            ['processed' => (int) $counts['total'] - (int) $counts['pending'], 'failed' => (int) $counts['failed'] + (int) $counts['conflict'], 'updated_at' => Plugin::nowUtc()],
            ['id' => $operationId],
            ['%d', '%d', '%s'],
            ['%d']
        );
        Events::log('operation_canceled', sprintf(
            /* translators: %d: operation ID. */
            __('عملیات #%d توسط کاربر لغو شد.', 'woo-quick-price-editor'),
            $operationId
        ), ['counts' => $counts], $operationId, 'warning');
        return true;
    }

    /**
     * Pauses an active operation after the current chunk.
     */
    public static function pause(int $operationId): bool
    {
        global $wpdb;
        $operation = self::get($operationId);
        if (!$operation || !in_array((string) $operation->status, ['pending', 'running'], true)) {
            return false;
        }
        $now = Plugin::nowUtc();
        $updated = $wpdb->update(
            Plugin::table('operations'),
            ['status' => 'paused', 'lease_owner' => '', 'lease_expires_at' => null, 'updated_at' => $now],
            ['id' => $operationId],
            ['%s', '%s', '%s', '%s'],
            ['%d']
        );
        if ($updated) {
            Events::log('operation_paused', sprintf(
                /* translators: %d: operation ID. */
                __('عملیات #%d به‌طور موقت متوقف شد.', 'woo-quick-price-editor'),
                $operationId
            ), [], $operationId, 'info');
        }
        return (bool) $updated;
    }

    /**
     * Resumes a paused operation.
     */
    public static function resume(int $operationId): bool
    {
        global $wpdb;
        $operation = self::get($operationId);
        if (!$operation || (string) $operation->status !== 'paused') {
            return false;
        }
        $now = Plugin::nowUtc();
        $updated = $wpdb->update(
            Plugin::table('operations'),
            ['status' => 'pending', 'updated_at' => $now],
            ['id' => $operationId],
            ['%s', '%s'],
            ['%d']
        );
        if (!$updated) {
            return false;
        }
        self::scheduleOperation($operationId);
        Events::log('operation_resumed', sprintf(
            /* translators: %d: operation ID. */
            __('عملیات #%d از سر گرفته شد.', 'woo-quick-price-editor'),
            $operationId
        ), [], $operationId, 'info');
        return true;
    }

    /**
     * Finalizes an operation and records its terminal status.
     */
    public static function finalizeOperation(int $operationId): void
    {
        global $wpdb;
        $operation = self::get($operationId);
        if (!$operation) {
            return;
        }
        $counts = self::counts($operationId);
        $pending = (int) ($counts['pending'] ?? 0);
        if ($pending > 0) {
            return;
        }
        $successes = (int) ($counts['applied'] ?? 0) + (int) ($counts['restored'] ?? 0);
        $failures = (int) ($counts['failed'] ?? 0);
        $conflicts = (int) ($counts['conflict'] ?? 0);
        if ($successes > 0 && ($failures > 0 || $conflicts > 0)) {
            $status = 'partial';
        } elseif ($failures > 0 && $successes === 0 && $conflicts === 0) {
            $status = 'failed';
        } elseif ($conflicts > 0 && $successes === 0 && $failures === 0) {
            $status = 'needs_review';
        } elseif ($conflicts > 0 && $successes === 0 && $failures > 0) {
            $status = 'failed';
        } elseif ($conflicts > 0 && $successes > 0) {
            $status = 'partial';
        } else {
            $status = 'completed';
        }
        $now = Plugin::nowUtc();
        $wpdb->update(
            Plugin::table('operations'),
            [
                'status' => $status,
                'processed' => (int) $counts['total'] - $pending,
                'failed' => $failures + $conflicts,
                'finished_at' => $now,
                'lease_owner' => '',
                'lease_expires_at' => null,
                'updated_at' => $now,
            ],
            ['id' => $operationId],
            ['%s', '%d', '%d', '%s', '%s', '%s', '%s'],
            ['%d']
        );
        $severity = in_array($status, ['completed'], true) ? 'info' : (in_array($status, ['failed', 'needs_review'], true) ? 'error' : 'warning');
        Events::log(
            'operation_finished',
            sprintf(
                /* translators: 1: operation ID, 2: final status, 3: applied/restored count, 4: skipped count, 5: conflict count, 6: failed count. */
                __('عملیات #%1$d پایان یافت (%2$s): اجراشده %3$d، ردشده %4$d، تعارض %5$d، ناموفق %6$d.', 'woo-quick-price-editor'),
                $operationId,
                $status,
                $successes,
                (int) ($counts['skipped'] ?? 0),
                $conflicts,
                $failures
            ),
            ['status' => $status, 'counts' => $counts],
            $operationId,
            $severity
        );
    }

    /**
     * Action Scheduler callback for `wcqpe_recover`: finds stale operations and
     * reschedules them without processing anything inline.
     */
    public static function recover(): void
    {
        global $wpdb;
        $operations = Plugin::table('operations');
        $now = Plugin::nowUtc();
        $staleBefore = gmdate('Y-m-d H:i:s', time() - self::STALE_SECONDS);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id FROM {$operations}
             WHERE status IN ('pending','running')
               AND (lease_expires_at IS NULL OR lease_expires_at < %s)
               AND updated_at < %s
             ORDER BY updated_at ASC LIMIT 20",
            $now,
            $staleBefore
        )) ?: [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            if (function_exists('as_has_scheduled_action') && as_has_scheduled_action('wcqpe_process_operation', [$id], 'wcqpe')) {
                continue;
            }
            $wpdb->query($wpdb->prepare(
                'UPDATE ' . $operations . " SET lease_owner = '', lease_expires_at = NULL, status = 'pending', updated_at = %s WHERE id = %d AND status IN ('pending','running')",
                $now,
                $id
            ));
            self::scheduleOperation($id);
            Events::log('operation_recovered', __('عملیات نیمه‌کاره دوباره زمان‌بندی شد.', 'woo-quick-price-editor'), [], $id, 'warning');
        }
    }

    /**
     * Retention cleanup (driven by `wcqpe_cleanup`): removes old events and
     * finished operations when `wcqpe_retention_days` is greater than zero.
     * Price history is never deleted automatically.
     */
    public static function cleanup(): void
    {
        global $wpdb;
        $days = (int) get_option(Install::OPTION_RETENTION_DAYS, 0);
        if ($days <= 0) {
            return;
        }
        $days = min($days, 3650);
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        $events = Plugin::table('events');
        $operations = Plugin::table('operations');
        $items = Plugin::table('operation_items');
        $deletedEvents = (int) $wpdb->query($wpdb->prepare("DELETE FROM {$events} WHERE created_at < %s", $cutoff));
        $staleIds = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$operations} WHERE status IN ('completed','partial','failed','canceled','needs_review') AND finished_at IS NOT NULL AND finished_at < %s LIMIT 500",
            $cutoff
        )) ?: [];
        $deletedOps = 0;
        if ($staleIds !== []) {
            $ids = array_values(array_map('intval', $staleIds));
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $wpdb->query($wpdb->prepare("DELETE FROM {$items} WHERE operation_id IN ({$placeholders})", ...$ids));
            $deletedOps = (int) $wpdb->query($wpdb->prepare("DELETE FROM {$operations} WHERE id IN ({$placeholders})", ...$ids));
        }
        if ($deletedEvents > 0 || $deletedOps > 0) {
            Events::log(
                'cleanup_completed',
                sprintf(
                    /* translators: 1: deleted event count, 2: deleted operation count, 3: retention days. */
                    __('پاک‌سازی داده‌های قدیمی انجام شد: %1$d رویداد و %2$d عملیات قدیمی‌تر از %3$d روز حذف شد؛ تاریخچه قیمت حفظ شد.', 'woo-quick-price-editor'),
                    $deletedEvents,
                    $deletedOps,
                    $days
                ),
                ['events' => $deletedEvents, 'operations' => $deletedOps, 'days' => $days]
            );
        }
    }

    public static function get(int $id): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('operations') . ' WHERE id = %d', $id));
        return $row ?: null;
    }

    /**
     * @return array<int, object>
     */
    public static function items(int $operationId, string $status = '', int $limit = 500): array
    {
        global $wpdb;
        $limit = max(1, min(1000, $limit));
        $table = Plugin::table('operation_items');
        if ($status !== '' && in_array($status, self::ITEM_STATUSES, true)) {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$table} WHERE operation_id = %d AND item_status = %s ORDER BY id ASC LIMIT %d",
                $operationId,
                $status,
                $limit
            )) ?: [];
        }
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE operation_id = %d ORDER BY id ASC LIMIT %d",
            $operationId,
            $limit
        )) ?: [];
    }

    /**
     * Paginated operation list for reports/dashboard.
     *
     * @param array<string, mixed> $filters
     * @return array{items:array<int, object>, total:int, pages:int, page:int}
     */
    public static function query(array $filters = [], int $page = 1, int $perPage = 30): array
    {
        global $wpdb;
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $table = Plugin::table('operations');
        $where = [];
        $values = [];
        $type = isset($filters['type']) && is_scalar($filters['type']) ? (string) $filters['type'] : '';
        if ($type !== '' && in_array($type, self::TYPES, true)) {
            $where[] = 'type = %s';
            $values[] = $type;
        }
        $status = isset($filters['status']) && is_scalar($filters['status']) ? (string) $filters['status'] : '';
        $allowedStatuses = ['pending', 'running', 'paused', 'completed', 'partial', 'failed', 'canceled', 'needs_review'];
        if ($status !== '' && in_array($status, $allowedStatuses, true)) {
            $where[] = 'status = %s';
            $values[] = $status;
        }
        $whereSql = $where === [] ? '1=1' : implode(' AND ', $where);
        $countSql = "SELECT COUNT(*) FROM {$table} WHERE {$whereSql}";
        $total = (int) ($values === []
            ? $wpdb->get_var($countSql)
            : $wpdb->get_var($wpdb->prepare($countSql, ...$values)));
        $pages = $perPage > 0 ? (int) ceil($total / $perPage) : 0;
        if ($total === 0) {
            return ['items' => [], 'total' => 0, 'pages' => 0, 'page' => $page];
        }
        $offset = ($page - 1) * $perPage;
        $listSql = "SELECT * FROM {$table} WHERE {$whereSql} ORDER BY id DESC LIMIT %d OFFSET %d";
        $listValues = array_merge($values, [$perPage, $offset]);
        $items = $wpdb->get_results($wpdb->prepare($listSql, ...$listValues)) ?: [];
        return ['items' => $items, 'total' => $total, 'pages' => $pages, 'page' => $page];
    }

    /**
     * @return array{total:int, active:int, failed:int, conflicts:int}
     */
    public static function dashboardCounts(): array
    {
        global $wpdb;
        $table = Plugin::table('operations');
        $items = Plugin::table('operation_items');
        $total = (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table}") ?: 0);
        $active = (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('pending','running')") ?: 0);
        $failed = (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('failed','partial','needs_review')") ?: 0);
        $conflicts = (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$items} WHERE item_status = 'conflict'") ?: 0);
        return ['total' => $total, 'active' => $active, 'failed' => $failed, 'conflicts' => $conflicts];
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeParams(string $json): array
    {
        $data = json_decode($json, true);
        return is_array($data) ? $data : [];
    }

    /**
     * @param mixed $json
     * @return array<string, string>|null
     */
    public static function decodeSnapshot($json): ?array
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        $out = [];
        foreach (['regular_price', 'sale_price', 'sale_from', 'sale_to'] as $key) {
            $out[$key] = isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : '';
        }
        return $out;
    }

    public static function cleanError(string $error): string
    {
        $error = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($error) : strip_tags($error);
        $error = trim(preg_replace('/\s+/', ' ', $error) ?? $error);
        if (function_exists('mb_substr')) {
            return mb_substr($error, 0, 500, 'UTF-8');
        }
        return substr($error, 0, 500);
    }

    public static function statusLabel(string $status): string
    {
        $map = [
            'pending' => __('در انتظار', 'woo-quick-price-editor'),
            'running' => __('در حال اجرا', 'woo-quick-price-editor'),
            'paused' => __('متوقف‌شده', 'woo-quick-price-editor'),
            'paused' => __('متوقف/موقت', 'woo-quick-price-editor'),
            'completed' => __('تکمیل‌شده', 'woo-quick-price-editor'),
            'partial' => __('تکمیل نسبی', 'woo-quick-price-editor'),
            'failed' => __('ناموفق', 'woo-quick-price-editor'),
            'canceled' => __('لغوشده', 'woo-quick-price-editor'),
            'needs_review' => __('نیازمند بازبینی', 'woo-quick-price-editor'),
        ];
        return $map[$status] ?? $status;
    }

    public static function typeLabel(string $type): string
    {
        $map = [
            'bulk_price' => __('قیمت‌گذاری گروهی', 'woo-quick-price-editor'),
            'import' => __('ورود CSV', 'woo-quick-price-editor'),
            'restore' => __('بازگردانی تاریخچه', 'woo-quick-price-editor'),
        ];
        return $map[$type] ?? $type;
    }

    public static function itemStatusLabel(string $status): string
    {
        $map = [
            'pending' => __('در انتظار', 'woo-quick-price-editor'),
            'applying' => __('در حال اعمال', 'woo-quick-price-editor'),
            'applied' => __('اعمال‌شده', 'woo-quick-price-editor'),
            'restored' => __('بازگردانده‌شده', 'woo-quick-price-editor'),
            'skipped' => __('ردشده', 'woo-quick-price-editor'),
            'conflict' => __('تعارض', 'woo-quick-price-editor'),
            'failed' => __('ناموفق', 'woo-quick-price-editor'),
        ];
        return $map[$status] ?? $status;
    }
}
