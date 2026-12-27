<?php
/**
 * Operations reports: filterable operation list, detail view with item
 * results and before/after snapshots, safe CSV export and read-only AJAX
 * status polling.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Reports
{
    public const STATUSES = ['pending', 'running', 'paused', 'completed', 'partial', 'failed', 'canceled', 'needs_review'];
    public const ITEM_STATUSES = ['pending', 'applied', 'restored', 'skipped', 'conflict', 'failed'];
    public const EXPORT_CAP = 10000;

    public static function registerHooks(): void
    {
        add_action('admin_post_wcqpe_export_operations', [self::class, 'handleExport']);
        add_action('admin_post_wcqpe_restore_operation', [self::class, 'handleRestoreOperation']);
        add_action('admin_post_wcqpe_operation_control', [self::class, 'handleOperationControl']);
        add_action('wp_ajax_wcqpe_operation_status', [self::class, 'ajaxOperationStatus']);
    }

    /**
     * One-click restore of a finished bulk/import/restore operation: builds the safe
     * restore preview from the history rows of that operation and shows it on
     * the history page (no price is changed until the preview is confirmed).
     */
    public static function handleRestoreOperation(): void
    {
        Admin::guardPost(Admin::CAP_RESTORE, 'wcqpe_restore_operation');
        $operationId = max(0, (int) Admin::scalarInput($_POST, 'operation_id'));
        $redirect = ['operation_id' => $operationId];
        if (empty($_POST['confirm_restore_op'])) {
            Admin::flash('error', __('برای بازگردانی این عملیات باید کادر تأیید صریح را علامت بزنید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-reports', $redirect);
        }
        $operation = Operations::get($operationId);
        if (!$operation) {
            Admin::flash('error', __('عملیات انتخابی پیدا نشد.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-reports');
        }
        if (in_array((string) $operation->status, Operations::ACTIVE_STATUSES, true)) {
            Admin::flash('error', __('این عملیات هنوز در حال اجراست؛ پس از پایان آن دوباره تلاش کنید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-reports', $redirect);
        }
        $historyIds = History::idsForOperation($operationId, History::MAX_RESTORE_ROWS);
        if ($historyIds === []) {
            Admin::flash('error', __('برای این عملیات تغییر قیمت قابل بازگردانی ثبت نشده است.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-reports', $redirect);
        }
        $plan = Operations::buildRestorePlan($historyIds);
        if (empty($plan['ok'])) {
            Admin::flash('error', (string) ($plan['error'] ?? __('ساخت پیش‌نمایش بازگردانی ناموفق بود.', 'woo-quick-price-editor')));
            Admin::redirect('wcqpe-reports', $redirect);
        }
        set_transient(Admin_History::RESTORE_PREFIX . get_current_user_id(), [
            'token' => wp_generate_password(32, false, false),
            'plan' => $plan,
            'created_at' => time(),
        ], 300);
        $message = __('پیش‌نمایش بازگردانی این عملیات آماده شد؛ آن را در صفحه تاریخچه بررسی و سپس تأیید کنید. هنوز هیچ قیمتی تغییر نکرده است.', 'woo-quick-price-editor');
        if (count($historyIds) >= History::MAX_RESTORE_ROWS) {
            /* translators: %d: maximum restore rows. */
            $message .= ' ' . sprintf(__('توجه: در این پیش‌نمایش فقط %d ردیف آخر این عملیات (که هنوز بازگردانی نشده‌اند) بررسی شد؛ پس از تأیید، دوباره دکمه بازگردانی را بزنید تا ردیف‌های قبلی بررسی شوند.', 'woo-quick-price-editor'), History::MAX_RESTORE_ROWS);
        }
        Admin::flash(count($historyIds) >= History::MAX_RESTORE_ROWS ? 'warning' : 'success', $message);
        Admin::redirect('wcqpe-history', ['restore' => '1']);
    }

    /**
     * Pauses, resumes or cancels an active operation.
     */
    public static function handleOperationControl(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_operation_control');
        $operationId = max(0, (int) Admin::scalarInput($_POST, 'operation_id'));
        $control = sanitize_key(Admin::scalarInput($_POST, 'control'));
        $redirect = ['operation_id' => $operationId];
        if ($operationId <= 0 || !Operations::get($operationId)) {
            Admin::flash('error', __('عملیات انتخابی پیدا نشد.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-reports');
        }
        $done = false;
        if ($control === 'pause') {
            $done = Operations::pause($operationId);
        } elseif ($control === 'resume') {
            $done = Operations::resume($operationId);
        } elseif ($control === 'cancel') {
            if (empty($_POST['confirm_cancel_op'])) {
                Admin::flash('error', __('برای لغو عملیات باید کادر تأیید صریح را علامت بزنید.', 'woo-quick-price-editor'));
                Admin::redirect('wcqpe-reports', $redirect);
            }
            $done = Operations::cancel($operationId);
        }
        if (!$done) {
            Admin::flash('warning', __('این تغییر وضعیت در حال حاضر برای عملیات انتخابی ممکن نیست.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-reports', $redirect);
        }
        $labels = [
            'pause' => __('عملیات به‌طور موقت متوقف شد؛ برای ادامه دکمه «ادامه» را بزنید.', 'woo-quick-price-editor'),
            'resume' => __('عملیات از سر گرفته شد و در پس‌زمینه ادامه می‌یابد.', 'woo-quick-price-editor'),
            'cancel' => __('عملیات لغو شد؛ موارد اعمال‌نشده دیگر اجرا نمی‌شوند.', 'woo-quick-price-editor'),
        ];
        Admin::flash('success', $labels[$control] ?? __('وضعیت عملیات تغییر کرد.', 'woo-quick-price-editor'));
        Admin::redirect('wcqpe-reports', $redirect);
    }

    public static function handleExport(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_export_operations');
        $filters = self::filtersFromRequest($_POST);
        if (!empty($filters['operation_id']) && !Operations::get((int) $filters['operation_id'])) {
            Admin::flash('error', __('عملیات انتخابی برای خروجی پیدا نشد.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-reports');
        }
        $export = self::buildExport($filters);
        $csv = Csv::build($export['headers'], $export['rows']);
        Events::log('operations_exported', sprintf(
            /* translators: %d: exported row count. */
            __('خروجی CSV امن گزارش عملیات با %d ردیف تولید شد.', 'woo-quick-price-editor'),
            count($export['rows'])
        ), [
            'rows' => count($export['rows']),
            'truncated' => !empty($export['truncated']),
            'scope' => !empty($filters['operation_id']) ? 'items' : 'summary',
        ]);
        $filename = !empty($filters['operation_id'])
            ? 'wcqpe-operation-items-' . (int) $filters['operation_id'] . '-' . gmdate('Ymd-His') . '.csv'
            : 'wcqpe-operations-' . gmdate('Ymd-His') . '.csv';
        self::sendCsv($filename, $csv);
    }

    public static function ajaxOperationStatus(): void
    {
        check_ajax_referer('wcqpe_operation_status', 'nonce');
        if (!current_user_can(Admin::CAP_PRICING)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست.', 'woo-quick-price-editor')], 403);
        }
        $id = isset($_REQUEST['operation_id']) && is_scalar($_REQUEST['operation_id'])
            ? max(0, (int) wp_unslash((string) $_REQUEST['operation_id']))
            : 0;
        if ($id <= 0) {
            wp_send_json_error(['message' => __('شناسه عملیات معتبر نیست.', 'woo-quick-price-editor')], 400);
        }
        $operation = Operations::get($id);
        if (!$operation) {
            wp_send_json_error(['message' => __('عملیات پیدا نشد.', 'woo-quick-price-editor')], 404);
        }
        $counts = Operations::counts($id);
        $status = (string) $operation->status;
        wp_send_json_success([
            'id' => $id,
            'type' => (string) $operation->type,
            'type_label' => Operations::typeLabel((string) $operation->type),
            'status' => $status,
            'status_label' => Operations::statusLabel($status),
            'total' => (int) $operation->total,
            'processed' => (int) $operation->processed,
            'failed' => (int) $operation->failed,
            'pending' => (int) ($counts['pending'] ?? 0),
            'counts' => array_map('intval', $counts),
            'updated_at' => (string) $operation->updated_at,
            'finished_at' => (string) ($operation->finished_at ?? ''),
            'error' => Operations::cleanError((string) ($operation->error ?? '')),
            'terminal' => in_array($status, ['completed', 'partial', 'failed', 'canceled', 'needs_review'], true),
        ]);
    }

    /**
     * @param array<string, mixed> $source
     * @return array{type?:string, status?:string, operation_id?:int, item_status?:string}
     */
    public static function filtersFromRequest(array $source): array
    {
        $filters = [];
        $type = sanitize_key(Admin::scalarInput($source, 'type'));
        if (in_array($type, Operations::TYPES, true)) {
            $filters['type'] = $type;
        }
        $status = sanitize_key(Admin::scalarInput($source, 'status'));
        if (in_array($status, self::STATUSES, true)) {
            $filters['status'] = $status;
        }
        $operationId = max(0, (int) Admin::scalarInput($source, 'operation_id', '0'));
        if ($operationId > 0) {
            $filters['operation_id'] = $operationId;
        }
        $itemStatus = sanitize_key(Admin::scalarInput($source, 'item_status'));
        if (in_array($itemStatus, self::ITEM_STATUSES, true)) {
            $filters['item_status'] = $itemStatus;
        }
        return $filters;
    }

    /**
     * Builds export headers/rows for either the operation summary or the items
     * of one operation.
     *
     * @param array<string, mixed> $filters
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, truncated:bool}
     */
    public static function buildExport(array $filters): array
    {
        $operationId = isset($filters['operation_id']) ? (int) $filters['operation_id'] : 0;
        if ($operationId > 0) {
            return self::buildItemsExport($operationId, (string) ($filters['item_status'] ?? ''));
        }
        return self::buildSummaryExport($filters);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, truncated:bool}
     */
    private static function buildSummaryExport(array $filters): array
    {
        $headers = [
            __('شناسه عملیات', 'woo-quick-price-editor'),
            __('نوع', 'woo-quick-price-editor'),
            __('وضعیت', 'woo-quick-price-editor'),
            __('کل موارد', 'woo-quick-price-editor'),
            __('اعمال/بازگردانده‌شده', 'woo-quick-price-editor'),
            __('ردشده', 'woo-quick-price-editor'),
            __('تعارض', 'woo-quick-price-editor'),
            __('ناموفق', 'woo-quick-price-editor'),
            __('در انتظار', 'woo-quick-price-editor'),
            __('ایجادکننده', 'woo-quick-price-editor'),
            __('زمان ایجاد (UTC)', 'woo-quick-price-editor'),
            __('زمان شروع (UTC)', 'woo-quick-price-editor'),
            __('زمان پایان (UTC)', 'woo-quick-price-editor'),
            __('خطا', 'woo-quick-price-editor'),
        ];
        $queryFilters = [
            'type' => isset($filters['type']) ? (string) $filters['type'] : '',
            'status' => isset($filters['status']) ? (string) $filters['status'] : '',
        ];
        $operations = [];
        $page = 1;
        $truncated = false;
        do {
            $result = Operations::query($queryFilters, $page, 100);
            foreach (($result['items'] ?? []) as $operation) {
                if (count($operations) >= self::EXPORT_CAP) {
                    $truncated = true;
                    break 2;
                }
                $operations[] = $operation;
            }
            $page++;
        } while ($page <= (int) ($result['pages'] ?? 0));

        $ids = array_map(static fn (object $operation): int => (int) $operation->id, $operations);
        $countsMap = self::countsForOperations($ids);
        $rows = [];
        foreach ($operations as $operation) {
            $id = (int) $operation->id;
            $c = $countsMap[$id] ?? self::emptyCounts();
            $rows[] = [
                $id,
                Operations::typeLabel((string) $operation->type),
                Operations::statusLabel((string) $operation->status),
                (int) $operation->total,
                (int) ($c['applied'] + $c['restored']),
                (int) $c['skipped'],
                (int) $c['conflict'],
                (int) $c['failed'],
                (int) $c['pending'],
                History::actorLabel((int) $operation->created_by),
                (string) $operation->created_at,
                (string) ($operation->started_at ?? ''),
                (string) ($operation->finished_at ?? ''),
                Operations::cleanError((string) ($operation->error ?? '')),
            ];
        }
        return ['headers' => $headers, 'rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, truncated:bool}
     */
    private static function buildItemsExport(int $operationId, string $itemStatus): array
    {
        global $wpdb;
        $headers = [
            __('شناسه قلم', 'woo-quick-price-editor'),
            __('شناسه عملیات', 'woo-quick-price-editor'),
            __('محصول / تنوع', 'woo-quick-price-editor'),
            __('شناسه محصول', 'woo-quick-price-editor'),
            __('شناسه تنوع', 'woo-quick-price-editor'),
            __('فیلد', 'woo-quick-price-editor'),
            __('مقدار قبل', 'woo-quick-price-editor'),
            __('مقدار بعد', 'woo-quick-price-editor'),
            __('وضعیت', 'woo-quick-price-editor'),
            __('خطا', 'woo-quick-price-editor'),
            __('زمان اعمال (UTC)', 'woo-quick-price-editor'),
            __('زمان بازگردانی (UTC)', 'woo-quick-price-editor'),
        ];
        $table = Plugin::table('operation_items');
        $sql = "SELECT * FROM {$table} WHERE operation_id = %d";
        $args = [$operationId];
        if ($itemStatus !== '' && in_array($itemStatus, self::ITEM_STATUSES, true)) {
            $sql .= ' AND item_status = %s';
            $args[] = $itemStatus;
        }
        $sql .= ' ORDER BY id ASC LIMIT %d';
        $args[] = self::EXPORT_CAP + 1;
        $items = $wpdb->get_results($wpdb->prepare($sql, ...$args)) ?: [];
        $truncated = count($items) > self::EXPORT_CAP;
        if ($truncated) {
            $items = array_slice($items, 0, self::EXPORT_CAP);
        }
        $rows = [];
        foreach ($items as $item) {
            $field = (string) $item->field;
            $before = Operations::decodeSnapshot($item->before_json ?? null);
            $after = Operations::decodeSnapshot($item->after_json ?? null);
            $oldValue = $before !== null ? (string) ($before[$field] ?? '') : '';
            $newValue = $after !== null ? (string) ($after[$field] ?? '') : '';
            $rows[] = [
                (int) $item->id,
                $operationId,
                Products::label((int) $item->product_id, (int) $item->variation_id),
                (int) $item->product_id,
                (int) $item->variation_id,
                Pricing::fieldLabel($field),
                $oldValue,
                $newValue,
                Operations::itemStatusLabel((string) $item->item_status),
                Operations::cleanError((string) ($item->error ?? '')),
                (string) ($item->applied_at ?? ''),
                (string) ($item->restored_at ?? ''),
            ];
        }
        return ['headers' => $headers, 'rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * @return array<string, int>
     */
    private static function emptyCounts(): array
    {
        return ['pending' => 0, 'applied' => 0, 'restored' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0];
    }

    /**
     * Aggregated item counts for a list of operations (single grouped query).
     *
     * @param array<int, int> $ids
     * @return array<int, array<string, int>>
     */
    private static function countsForOperations(array $ids): array
    {
        global $wpdb;
        $clean = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $clean[$id] = true;
            }
        }
        $clean = array_keys($clean);
        if ($clean === []) {
            return [];
        }
        $table = Plugin::table('operation_items');
        $map = [];
        foreach (array_chunk($clean, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT operation_id, item_status, COUNT(*) AS total FROM {$table} WHERE operation_id IN ({$placeholders}) GROUP BY operation_id, item_status",
                ...$chunk
            )) ?: [];
            foreach ($rows as $row) {
                $opId = (int) $row->operation_id;
                if (!isset($map[$opId])) {
                    $map[$opId] = self::emptyCounts();
                }
                $status = (string) $row->item_status;
                if (array_key_exists($status, $map[$opId])) {
                    $map[$opId][$status] = (int) $row->total;
                }
            }
        }
        return $map;
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PRICING);
        $filters = self::filtersFromRequest($_GET);
        $operationId = (int) ($filters['operation_id'] ?? 0);

        echo '<div class="wrap wcqpe-wrap">';
        Admin::renderNotices();
        if ($operationId > 0) {
            self::renderDetail($operationId, $filters);
            echo '</div>';
            return;
        }

        $counts = Operations::dashboardCounts();
        Admin::pageHeader(
            __('گزارش عملیات', 'woo-quick-price-editor'),
            __('وضعیت عملیات قیمت‌گذاری گروهی، ورود CSV و بازگردانی را اینجا ببینید: پیشرفت، نتیجه هر قلم (قبل/بعد)، خطاها و خروجی CSV امن. عملیات‌ها در پس‌زمینه و به‌صورت دسته‌ای اجرا می‌شوند تا صفحه کند نشود.', 'woo-quick-price-editor')
        );
        if (!Plugin::asAvailable()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Action Scheduler در دسترس نیست؛ عملیات جدید ایجاد نمی‌شود.', 'woo-quick-price-editor') . '</p></div>';
        }
        echo '<div class="wcqpe-cards">';
        Admin::statCard(__('کل عملیات', 'woo-quick-price-editor'), (string) $counts['total']);
        Admin::statCard(__('در انتظار / در حال اجرا', 'woo-quick-price-editor'), (string) $counts['active']);
        Admin::statCard(__('ناموفق / نسبی / نیازمند بازبینی', 'woo-quick-price-editor'), (string) $counts['failed']);
        Admin::statCard(__('اقلام متعارض', 'woo-quick-price-editor'), (string) $counts['conflicts']);
        echo '</div>';

        $typeFilter = (string) ($filters['type'] ?? '');
        $statusFilter = (string) ($filters['status'] ?? '');
        echo '<section class="wcqpe-panel"><h2>' . esc_html__('فیلتر و خروجی', 'woo-quick-price-editor') . '</h2>';
        echo '<form method="get" class="wcqpe-filter-form"><input type="hidden" name="page" value="wcqpe-reports">';
        echo '<label for="wcqpe-rep-type">' . esc_html__('نوع عملیات', 'woo-quick-price-editor') . '</label> ';
        echo '<select id="wcqpe-rep-type" name="type"><option value="">' . esc_html__('همه نوع‌ها', 'woo-quick-price-editor') . '</option>';
        foreach (Operations::TYPES as $typeOption) {
            echo '<option value="' . esc_attr($typeOption) . '"' . selected($typeFilter, $typeOption, false) . '>' . esc_html(Operations::typeLabel($typeOption)) . '</option>';
        }
        echo '</select> ';
        echo '<label for="wcqpe-rep-status">' . esc_html__('وضعیت', 'woo-quick-price-editor') . '</label> ';
        echo '<select id="wcqpe-rep-status" name="status"><option value="">' . esc_html__('همه وضعیت‌ها', 'woo-quick-price-editor') . '</option>';
        foreach (self::STATUSES as $statusOption) {
            echo '<option value="' . esc_attr($statusOption) . '"' . selected($statusFilter, $statusOption, false) . '>' . esc_html(Operations::statusLabel($statusOption)) . '</option>';
        }
        echo '</select> ';
        submit_button(__('اعمال فیلتر', 'woo-quick-price-editor'), 'secondary', '', false);
        echo ' <a class="button-link" href="' . esc_url(admin_url('admin.php?page=wcqpe-reports')) . '">' . esc_html__('حذف فیلترها', 'woo-quick-price-editor') . '</a>';
        echo '</form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-inline-form">';
        echo '<input type="hidden" name="action" value="wcqpe_export_operations">';
        echo '<input type="hidden" name="type" value="' . esc_attr($typeFilter) . '">';
        echo '<input type="hidden" name="status" value="' . esc_attr($statusFilter) . '">';
        Admin::nonceField('wcqpe_export_operations');
        echo '<button class="button" type="submit">' . esc_html__('خروجی CSV امن خلاصه عملیات (حداکثر ۱۰٬۰۰۰ ردیف)', 'woo-quick-price-editor') . '</button> ';
        echo '<span class="wcqpe-muted">' . esc_html__('سلول‌های CSV در برابر فرمول‌های صفحه‌گسترده محافظت می‌شوند.', 'woo-quick-price-editor') . '</span>';
        echo '</form></section>';

        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $result = Operations::query(['type' => $typeFilter, 'status' => $statusFilter], $paged, 30);
        $ids = array_map(static fn (object $operation): int => (int) $operation->id, ($result['items'] ?? []));
        $countsMap = self::countsForOperations($ids);

        echo '<section class="wcqpe-panel"><h2>' . esc_html__('فهرست عملیات', 'woo-quick-price-editor') . '</h2>';
        echo '<p class="wcqpe-meta">' . esc_html(Admin::faDigits(sprintf(
            /* translators: %d: total matching operations. */
            __('%d عملیات مطابق فیلتر پیدا شد.', 'woo-quick-price-editor'),
            (int) $result['total']
        ))) . '</p>';
        echo '<div class="wcqpe-table-wrap"><table class="widefat striped wcqpe-table"><thead><tr>';
        echo '<th>#</th><th>' . esc_html__('نوع', 'woo-quick-price-editor') . '</th><th>' . esc_html__('وضعیت', 'woo-quick-price-editor') . '</th><th>' . esc_html__('پیشرفت', 'woo-quick-price-editor') . '</th><th>' . esc_html__('نتایج اقلام', 'woo-quick-price-editor') . '</th><th>' . esc_html__('ایجادکننده', 'woo-quick-price-editor') . '</th><th>' . esc_html__('ایجاد (فروشگاه / UTC)', 'woo-quick-price-editor') . '</th><th>' . esc_html__('پایان (UTC)', 'woo-quick-price-editor') . '</th><th>' . esc_html__('اقدام', 'woo-quick-price-editor') . '</th>';
        echo '</tr></thead><tbody>';
        if (($result['items'] ?? []) === []) {
            echo '<tr><td colspan="9" class="wcqpe-muted">' . esc_html__('عملیاتی با این فیلتر پیدا نشد.', 'woo-quick-price-editor') . '</td></tr>';
        }
        foreach (($result['items'] ?? []) as $operation) {
            $id = (int) $operation->id;
            $c = $countsMap[$id] ?? self::emptyCounts();
            echo '<tr>';
            echo '<td>' . esc_html((string) $id) . '</td>';
            echo '<td>' . esc_html(Operations::typeLabel((string) $operation->type)) . '</td>';
            echo '<td>' . wp_kses_post(Admin::operationBadge((string) $operation->status)) . '</td>';
            echo '<td><span dir="ltr">' . esc_html((string) (int) $operation->processed . ' / ' . (string) (int) $operation->total) . '</span><br><small>' . esc_html__('در انتظار:', 'woo-quick-price-editor') . ' ' . esc_html(Admin::faDigits((string) $c['pending'])) . '</small></td>';
            echo '<td><small>' . esc_html(Admin::faDigits(sprintf(
                /* translators: 1: applied/restored count, 2: skipped count, 3: conflict count, 4: failed count. */
                __('موفق %1$d · رد %2$d · تعارض %3$d · ناموفق %4$d', 'woo-quick-price-editor'),
                (int) ($c['applied'] + $c['restored']),
                (int) $c['skipped'],
                (int) $c['conflict'],
                (int) $c['failed']
            ))) . '</small></td>';
            echo '<td>' . esc_html(History::actorLabel((int) $operation->created_by)) . '</td>';
            echo '<td dir="ltr">' . esc_html(Schedule::formatForStore((string) $operation->created_at)) . '<br><small>' . esc_html((string) $operation->created_at) . '</small></td>';
            echo '<td dir="ltr">' . esc_html((string) ($operation->finished_at ?? '—')) . '</td>';
            echo '<td class="wcqpe-actions"><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=wcqpe-reports&operation_id=' . $id)) . '">' . esc_html__('جزئیات', 'woo-quick-price-editor') . '</a> <a class="button button-small" href="' . esc_url(admin_url('admin.php?page=wcqpe-history&operation_id=' . $id)) . '">' . esc_html__('تاریخچه', 'woo-quick-price-editor') . '</a></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        Admin::renderPagination((int) $result['page'], (int) $result['pages'], (int) $result['total'], [
            'page' => 'wcqpe-reports',
            'type' => $typeFilter,
            'status' => $statusFilter,
        ]);
        echo '</section></div>';
    }

    /**
     * @param array<string, mixed> $filters
     */
    private static function renderDetail(int $operationId, array $filters): void
    {
        $operation = Operations::get($operationId);
        Admin::pageHeader(__('جزئیات عملیات', 'woo-quick-price-editor'));
        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=wcqpe-reports')) . '">' . esc_html__('بازگشت به فهرست عملیات', 'woo-quick-price-editor') . '</a></p>';
        if (!$operation) {
            echo '<section class="wcqpe-panel"><p class="wcqpe-warning">' . esc_html__('عملیات انتخابی پیدا نشد.', 'woo-quick-price-editor') . '</p></section>';
            return;
        }
        $counts = Operations::counts($operationId);
        $params = Operations::decodeParams((string) ($operation->params_json ?? ''));
        $rule = is_array($params['rule'] ?? null) ? $params['rule'] : null;
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : (int) $operation->created_by;
        $status = (string) $operation->status;
        $isActive = in_array($status, Operations::ACTIVE_STATUSES, true);
        $error = Operations::cleanError((string) ($operation->error ?? ''));
        $itemStatus = (string) ($filters['item_status'] ?? '');

        echo '<section class="wcqpe-panel" id="wcqpe-operation-detail" data-wcqpe-operation-id="' . esc_attr((string) $operationId) . '" data-wcqpe-operation-active="' . esc_attr($isActive ? '1' : '0') . '">';
        echo '<h2>' . esc_html(sprintf(
            /* translators: 1: operation ID, 2: operation type label. */
            __('عملیات #%1$d: %2$s', 'woo-quick-price-editor'),
            $operationId,
            Operations::typeLabel((string) $operation->type)
        )) . '</h2>';
        echo '<p class="wcqpe-meta">' . wp_kses_post(Admin::operationBadge($status)) . ' <span data-wcqpe-operation-status-text aria-live="polite" aria-atomic="true">' . esc_html(Operations::statusLabel($status)) . '</span></p>';
        echo '<div class="wcqpe-cards">';
        Admin::statCard(__('کل موارد', 'woo-quick-price-editor'), (string) (int) $counts['total']);
        Admin::statCard(__('در انتظار', 'woo-quick-price-editor'), (string) (int) $counts['pending']);
        Admin::statCard(__('اعمال/بازگردانده‌شده', 'woo-quick-price-editor'), (string) ((int) $counts['applied'] + (int) $counts['restored']));
        Admin::statCard(__('ردشده', 'woo-quick-price-editor'), (string) (int) $counts['skipped']);
        Admin::statCard(__('تعارض', 'woo-quick-price-editor'), (string) (int) $counts['conflict']);
        Admin::statCard(__('ناموفق', 'woo-quick-price-editor'), (string) (int) $counts['failed']);
        echo '</div>';
        echo '<p class="wcqpe-meta">' . esc_html(sprintf(
            /* translators: 1: actor label, 2: operation type, 3: creation time UTC, 4: start time UTC, 5: finish time UTC. */
            __('نوع: %1$s · ایجادکننده: %2$s · ایجاد (UTC): %3$s · شروع (UTC): %4$s · پایان (UTC): %5$s', 'woo-quick-price-editor'),
            Operations::typeLabel((string) $operation->type),
            History::actorLabel($actorId),
            (string) $operation->created_at,
            (string) ($operation->started_at ?? '—'),
            (string) ($operation->finished_at ?? '—')
        )) . '</p>';
        if ($rule !== null) {
            echo '<p class="wcqpe-meta">' . esc_html__('قاعده:', 'woo-quick-price-editor') . ' ' . esc_html(Pricing::ruleSummary($rule)) . '</p>';
        }
        if ($error !== '') {
            echo '<div class="notice notice-error inline"><p>' . esc_html($error) . '</p></div>';
        }
        if ($isActive) {
            echo '<p class="wcqpe-muted" data-wcqpe-operation-poll="1">' . esc_html__('این عملیات در پس‌زمینه و به‌صورت دسته‌ای اجرا می‌شود و وضعیت آن در همین صفحه به‌روزرسانی می‌شود. اگر اجرای قبلی قطع شود، زمان‌بند وردپرس آن را از همان‌جا ادامه می‌دهد و صفحه کند نمی‌شود.', 'woo-quick-price-editor') . '</p>';
        }
        if ($isActive && current_user_can(Admin::CAP_PRICING)) {
            echo '<div class="wcqpe-operation-controls">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-inline-form">';
            echo '<input type="hidden" name="action" value="wcqpe_operation_control">';
            echo '<input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
            Admin::nonceField('wcqpe_operation_control');
            echo '<button class="button" type="submit" name="control" value="pause">' . esc_html__('توقف موقت', 'woo-quick-price-editor') . '</button>';
            echo '</form> ';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-inline-form wcqpe-apply-form">';
            echo '<input type="hidden" name="action" value="wcqpe_operation_control">';
            echo '<input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
            Admin::nonceField('wcqpe_operation_control');
            echo '<label class="wcqpe-confirm-line"><input type="checkbox" name="confirm_cancel_op" value="1" required> ' . esc_html__('تأیید می‌کنم موارد اعمال‌نشده این عملیات دیگر اجرا نشوند.', 'woo-quick-price-editor') . '</label> ';
            echo '<button class="button button-link-delete" type="submit" name="control" value="cancel" data-confirm="' . esc_attr__('این عملیات لغو شود؟ موارد اعمال‌نشده دیگر اجرا نمی‌شوند.', 'woo-quick-price-editor') . '">' . esc_html__('لغو عملیات', 'woo-quick-price-editor') . '</button>';
            echo '</form>';
            echo '</div>';
        } elseif ($status === 'paused' && current_user_can(Admin::CAP_PRICING)) {
            echo '<div class="wcqpe-operation-controls">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-inline-form">';
            echo '<input type="hidden" name="action" value="wcqpe_operation_control">';
            echo '<input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
            Admin::nonceField('wcqpe_operation_control');
            echo '<button class="button button-primary" type="submit" name="control" value="resume">' . esc_html__('ادامه عملیات', 'woo-quick-price-editor') . '</button>';
            echo '</form> ';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-inline-form wcqpe-apply-form">';
            echo '<input type="hidden" name="action" value="wcqpe_operation_control">';
            echo '<input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
            Admin::nonceField('wcqpe_operation_control');
            echo '<label class="wcqpe-confirm-line"><input type="checkbox" name="confirm_cancel_op" value="1" required> ' . esc_html__('تأیید می‌کنم موارد اعمال‌نشده این عملیات دیگر اجرا نشوند.', 'woo-quick-price-editor') . '</label> ';
            echo '<button class="button button-link-delete" type="submit" name="control" value="cancel" data-confirm="' . esc_attr__('این عملیات لغو شود؟ موارد اعمال‌نشده دیگر اجرا نمی‌شوند.', 'woo-quick-price-editor') . '">' . esc_html__('لغو عملیات', 'woo-quick-price-editor') . '</button>';
            echo '</form>';
            echo '</div>';
        }
        if (current_user_can(Admin::CAP_RESTORE)
            && !$isActive
            && in_array((string) $operation->type, Operations::TYPES, true)
            && ((int) $counts['applied'] + (int) $counts['restored']) > 0) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-inline-form wcqpe-apply-form">';
            echo '<input type="hidden" name="action" value="wcqpe_restore_operation">';
            echo '<input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
            Admin::nonceField('wcqpe_restore_operation');
            echo '<label class="wcqpe-confirm-line"><input type="checkbox" name="confirm_restore_op" value="1" required> ' . esc_html__('تأیید می‌کنم قیمت‌های اعمال‌شده این عملیات (فقط در صورت عدم تغییر جدید) برگردانده شوند.', 'woo-quick-price-editor') . '</label> ';
            echo '<button class="button" type="submit" data-confirm="' . esc_attr__('پیش‌نمایش بازگردانی همه تغییرات این عملیات ساخته شود؟', 'woo-quick-price-editor') . '">' . esc_html__('بازگردانی همه تغییرات این عملیات (با پیش‌نمایش امن)', 'woo-quick-price-editor') . '</button>';
            echo '</form>';
            echo '<p class="wcqpe-muted">' . esc_html__('ابتدا پیش‌نمایش امن در صفحه تاریخچه ساخته می‌شود؛ هیچ قیمتی تا تأیید نهایی تغییر نمی‌کند و قیمت‌های تغییرکرده بعدی حفظ می‌شوند.', 'woo-quick-price-editor') . '</p>';
        }
        echo '</section>';

        echo '<section class="wcqpe-panel"><h2>' . esc_html__('رخدادهای این عملیات', 'woo-quick-price-editor') . '</h2>';
        Admin::renderEventTable(Events::forOperation($operationId, 50));
        echo '</section>';

        echo '<section class="wcqpe-panel"><h2>' . esc_html__('اقلام عملیات', 'woo-quick-price-editor') . '</h2>';
        echo '<form method="get" class="wcqpe-filter-form"><input type="hidden" name="page" value="wcqpe-reports"><input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
        echo '<label for="wcqpe-rep-item-status">' . esc_html__('وضعیت قلم', 'woo-quick-price-editor') . '</label> ';
        echo '<select id="wcqpe-rep-item-status" name="item_status"><option value="">' . esc_html__('همه وضعیت‌ها', 'woo-quick-price-editor') . '</option>';
        foreach (self::ITEM_STATUSES as $option) {
            echo '<option value="' . esc_attr($option) . '"' . selected($itemStatus, $option, false) . '>' . esc_html(Operations::itemStatusLabel($option)) . '</option>';
        }
        echo '</select> ';
        submit_button(__('اعمال فیلتر', 'woo-quick-price-editor'), 'secondary', '', false);
        echo ' <a class="button-link" href="' . esc_url(admin_url('admin.php?page=wcqpe-reports&operation_id=' . $operationId)) . '">' . esc_html__('حذف فیلتر', 'woo-quick-price-editor') . '</a>';
        echo '</form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-inline-form">';
        echo '<input type="hidden" name="action" value="wcqpe_export_operations">';
        echo '<input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
        echo '<input type="hidden" name="item_status" value="' . esc_attr($itemStatus) . '">';
        Admin::nonceField('wcqpe_export_operations');
        echo '<button class="button" type="submit">' . esc_html__('خروجی CSV امن اقلام این عملیات (قبل/بعد و خطاها، حداکثر ۱۰٬۰۰۰ ردیف)', 'woo-quick-price-editor') . '</button>';
        echo '</form>';

        $items = Operations::items($operationId, $itemStatus, 500);
        echo '<div class="wcqpe-table-wrap"><table class="widefat striped wcqpe-table"><thead><tr>';
        echo '<th>#</th><th>' . esc_html__('محصول / تنوع', 'woo-quick-price-editor') . '</th><th>' . esc_html__('فیلد', 'woo-quick-price-editor') . '</th><th>' . esc_html__('قبل', 'woo-quick-price-editor') . '</th><th>' . esc_html__('بعد', 'woo-quick-price-editor') . '</th><th>' . esc_html__('وضعیت', 'woo-quick-price-editor') . '</th><th>' . esc_html__('خطا', 'woo-quick-price-editor') . '</th><th>' . esc_html__('اعمال/بازگردانی (UTC)', 'woo-quick-price-editor') . '</th>';
        echo '</tr></thead><tbody>';
        if ($items === []) {
            echo '<tr><td colspan="8" class="wcqpe-muted">' . esc_html__('قلمی با این فیلتر پیدا نشد.', 'woo-quick-price-editor') . '</td></tr>';
        }
        foreach ($items as $item) {
            $productId = (int) $item->product_id;
            $variationId = (int) $item->variation_id;
            $field = (string) $item->field;
            $before = Operations::decodeSnapshot($item->before_json ?? null);
            $after = Operations::decodeSnapshot($item->after_json ?? null);
            $oldValue = $before !== null ? (string) ($before[$field] ?? '') : '';
            $newValue = $after !== null ? (string) ($after[$field] ?? '') : '';
            echo '<tr>';
            echo '<td>' . esc_html((string) (int) $item->id) . '</td>';
            echo '<td><strong>' . esc_html(Products::label($productId, $variationId)) . '</strong><br><small dir="ltr">#' . esc_html((string) $productId) . ($variationId > 0 ? ' / #' . esc_html((string) $variationId) : '') . '</small></td>';
            echo '<td>' . esc_html(Pricing::fieldLabel($field)) . '</td>';
            echo '<td>' . esc_html(Admin::money($oldValue)) . '</td>';
            echo '<td><strong>' . esc_html(Admin::money($newValue)) . '</strong></td>';
            echo '<td>' . wp_kses_post(Admin::itemBadge((string) $item->item_status)) . '</td>';
            echo '<td><small class="wcqpe-error-text">' . esc_html(Operations::cleanError((string) ($item->error ?? ''))) . '</small></td>';
            echo '<td><small>' . esc_html__('اعمال:', 'woo-quick-price-editor') . ' <span dir="ltr">' . esc_html((string) ($item->applied_at ?? '—')) . '</span><br>' . esc_html__('بازگردانی:', 'woo-quick-price-editor') . ' <span dir="ltr">' . esc_html((string) ($item->restored_at ?? '—')) . '</span></small></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if (count($items) >= 500) {
            echo '<p class="wcqpe-warning">' . esc_html__('حداکثر ۵۰۰ قلم در این جدول نمایش داده شد؛ برای دریافت همه اقلام از خروجی CSV امن استفاده کنید.', 'woo-quick-price-editor') . '</p>';
        }
        echo '<p class="wcqpe-muted">' . esc_html__('قیمت‌های متعارض هرگز بازنویسی نمی‌شوند و تغییرات جدید مدیر حفظ می‌شوند.', 'woo-quick-price-editor') . '</p>';
        echo '</section>';
    }

    private static function sendCsv(string $filename, string $csv): void
    {
        if (defined('WCQPE_TESTING') && WCQPE_TESTING) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only control-flow signal; never rendered.
            throw new \RuntimeException('WCQPE_CSV:' . $filename);
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
        header('X-Content-Type-Options: nosniff');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body is escaped by Csv::safeCell and sent as a file attachment.
        echo "\xEF\xBB\xBF" . $csv;
        exit;
    }
}
