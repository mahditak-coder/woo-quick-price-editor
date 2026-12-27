<?php
/**
 * CSV import/export admin page: template, current-price export, upload or
 * paste import with preview, token and explicit confirmation.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Import
{
    public const PREVIEW_PREFIX = 'wcqpe_import_preview_';
    private const PREVIEW_TTL = 900;

    public static function registerHooks(): void
    {
        add_action('admin_post_wcqpe_import_preview', [self::class, 'handlePreview']);
        add_action('admin_post_wcqpe_import_apply', [self::class, 'handleApply']);
        add_action('admin_post_wcqpe_import_template', [self::class, 'handleTemplate']);
        add_action('admin_post_wcqpe_import_export_current', [self::class, 'handleExportCurrent']);
    }

    public static function handleTemplate(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_import_template');
        self::sendCsv('wcqpe-price-import-template.csv', Import::templateCsv());
    }

    public static function handleExportCurrent(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_import_export_current');
        $export = Import::exportCurrent();
        $csv = Csv::build($export['headers'], $export['rows']);
        Events::log('import_export_current', sprintf(
            /* translators: %d: exported row count. */
            __('خروجی CSV قیمت‌های فعلی با %d ردیف تولید شد.', 'woo-quick-price-editor'),
            count($export['rows'])
        ), ['rows' => count($export['rows']), 'truncated' => !empty($export['truncated'])]);
        self::sendCsv('wcqpe-current-prices-' . gmdate('Ymd-His') . '.csv', $csv);
    }

    public static function handlePreview(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_import_preview');
        $csv = self::readInput();
        if ($csv === '') {
            Admin::flash('error', __('فایل CSV انتخاب کنید یا متن CSV را جای‌گذاری کنید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-import');
        }
        $plan = Import::buildPlan($csv);
        if (empty($plan['ok'])) {
            Admin::flash('error', (string) ($plan['error'] ?? __('ساخت پیش‌نمایش ورود ناموفق بود.', 'woo-quick-price-editor')));
            Admin::redirect('wcqpe-import');
        }
        $counts = self::planCounts($plan);
        set_transient(self::PREVIEW_PREFIX . get_current_user_id(), [
            'token' => wp_generate_password(32, false, false),
            'plan' => $plan,
            'created_at' => time(),
        ], self::PREVIEW_TTL);
        $message = sprintf(
            /* translators: 1: rows read, 2: pending, 3: conflict, 4: skipped rows. */
            __('پیش‌نمایش ورود CSV آماده شد: %1$d ردیف خوانده شد؛ %2$d مورد قابل اعمال، %3$d تعارض (اعمال نمی‌شود)، %4$d ردیف رد شد. هیچ قیمتی هنوز تغییر نکرده است.', 'woo-quick-price-editor'),
            (int) ($plan['total_rows'] ?? 0),
            $counts['pending'],
            $counts['conflict'],
            (int) ($plan['skipped_rows'] ?? 0)
        );
        Admin::flash($counts['conflict'] > 0 || (int) ($plan['skipped_rows'] ?? 0) > 0 ? 'warning' : 'success', $message);
        Admin::redirect('wcqpe-import', ['preview' => '1']);
    }

    public static function handleApply(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_import_apply');
        $key = self::PREVIEW_PREFIX . get_current_user_id();
        $stored = get_transient($key);
        $token = Admin::scalarInput($_POST, 'preview_token');
        if (!is_array($stored) || !isset($stored['plan']) || !is_array($stored['plan']) || empty($stored['token'])) {
            Admin::flash('error', __('پیش‌نمایش ورود معتبر یا منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-import');
        }
        if ($token === '' || !hash_equals((string) $stored['token'], $token)) {
            Admin::flash('error', __('توکن پیش‌نمایش ورود معتبر نیست؛ دوباره پیش‌نمایش بگیرید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-import');
        }
        if ((time() - (int) ($stored['created_at'] ?? 0)) > self::PREVIEW_TTL) {
            delete_transient($key);
            Admin::flash('error', __('پیش‌نمایش ورود منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-import');
        }
        if (empty($_POST['confirm_import'])) {
            Admin::flash('error', __('برای اعمال تغییرات باید کادر تأیید صریح را علامت بزنید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-import', ['preview' => '1']);
        }
        $counts = self::planCounts($stored['plan']);
        if ($counts['pending'] === 0) {
            delete_transient($key);
            Admin::flash('error', __('هیچ مورد قابل اعمالی در پیش‌نمایش ورود وجود ندارد؛ عملیاتی ایجاد نشد.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-import');
        }
        $result = Operations::createFromImportPlan($stored['plan'], get_current_user_id());
        delete_transient($key);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('ایجاد عملیات ورود ناموفق بود.', 'woo-quick-price-editor')));
            Admin::redirect('wcqpe-import');
        }
        $operationId = (int) ($result['id'] ?? 0);
        Admin::flash('success', sprintf(
            /* translators: 1: operation ID, 2: pending count. */
            __('عملیات ورود CSV #%1$d ایجاد شد و در پس‌زمینه اجرا می‌شود (%2$d مورد در انتظار). وضعیت را در گزارش عملیات ببینید.', 'woo-quick-price-editor'),
            $operationId,
            $counts['pending']
        ));
        Admin::redirect('wcqpe-reports', ['operation_id' => $operationId]);
    }

    private static function readInput(): string
    {
        $text = trim(Admin::scalarInput($_POST, 'csv_text'));
        if ($text !== '') {
            return substr($text, 0, Import::MAX_BYTES);
        }
        if (isset($_FILES['csv_file']) && is_array($_FILES['csv_file'])) {
            $file = $_FILES['csv_file'];
            $tmp = isset($file['tmp_name']) && is_scalar($file['tmp_name']) ? (string) $file['tmp_name'] : '';
            $size = isset($file['size']) ? (int) $file['size'] : 0;
            $name = isset($file['name']) && is_scalar($file['name']) ? sanitize_file_name((string) $file['name']) : '';
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($tmp === '' || !is_uploaded_file($tmp)) {
                return '';
            }
            if ($size <= 0 || $size > Import::MAX_BYTES) {
                return '';
            }
            if (!in_array($ext, ['csv', 'txt', 'tsv'], true)) {
                return '';
            }
            $content = file_get_contents($tmp, false, null, 0, Import::MAX_BYTES);
            return is_string($content) ? $content : '';
        }
        return '';
    }

    /**
     * @param array<string, mixed> $plan
     * @return array{pending:int, conflict:int, skipped:int, failed:int}
     */
    private static function planCounts(array $plan): array
    {
        $counts = ['pending' => 0, 'conflict' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ((array) ($plan['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $status = (string) ($item['item_status'] ?? '');
            if (isset($counts[$status])) {
                $counts[$status]++;
            }
        }
        return $counts;
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PRICING);
        echo '<div class="wrap wcqpe-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('ورود و خروج CSV قیمت‌ها', 'woo-quick-price-editor'),
            __('قیمت‌های فعلی را خروجی بگیرید، در Excel ویرایش کنید و دوباره وارد کنید. ورود همیشه اول پیش‌نمایش دارد؛ ردیف نامعتبر رد می‌شود، قیمت فروش بالاتر از قیمت عادی پذیرفته نمی‌شود و قیمت‌هایی که تغییر کرده‌اند یا تداخل دارند بدون بازنویسی کنار گذاشته می‌شوند. اعمال نهایی در پس‌زمینه و با همان موتور امن انجام می‌شود.', 'woo-quick-price-editor')
        );

        echo '<section class="wcqpe-panel"><h2>' . esc_html__('مرحله ۱: دریافت فایل', 'woo-quick-price-editor') . '</h2>';
        echo '<div class="wcqpe-export-row">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-inline-form">';
        echo '<input type="hidden" name="action" value="wcqpe_import_export_current">';
        Admin::nonceField('wcqpe_import_export_current');
        echo '<button class="button" type="submit">' . esc_html__('خروجی CSV قیمت‌های فعلی همه محصولات (حداکثر ۱۰٬۰۰۰ ردیف)', 'woo-quick-price-editor') . '</button>';
        echo '</form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-inline-form">';
        echo '<input type="hidden" name="action" value="wcqpe_import_template">';
        Admin::nonceField('wcqpe_import_template');
        echo '<button class="button" type="submit">' . esc_html__('دانلود قالب خالی CSV', 'woo-quick-price-editor') . '</button>';
        echo '</form></div>';
        echo '<p class="wcqpe-muted">' . esc_html__('ستون‌ها: product_id، variation_id (برای تنوع)، sku، regular_price، sale_price. برای هر محصول یا تنوع می‌توانید یکی از شناسه یا SKU را وارد کنید. خانه قیمت خالی یعنی «بدون تغییر»؛ برای حذف قیمت فروش از صفحه «ویرایش سریع قیمت» استفاده کنید.', 'woo-quick-price-editor') . '</p>';
        echo '</section>';

        echo '<section class="wcqpe-panel"><h2>' . esc_html__('مرحله ۲: بارگذاری و پیش‌نمایش', 'woo-quick-price-editor') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data" class="wcqpe-form">';
        echo '<input type="hidden" name="action" value="wcqpe_import_preview">';
        Admin::nonceField('wcqpe_import_preview');
        echo '<p><label for="wcqpe-csv-file"><strong>' . esc_html__('فایل CSV (حداکثر ۲ مگابایت)', 'woo-quick-price-editor') . '</strong></label><br>';
        echo '<input type="file" id="wcqpe-csv-file" name="csv_file" accept=".csv,.txt,.tsv,text/csv"></p>';
        echo '<p><label for="wcqpe-csv-text"><strong>' . esc_html__('یا متن CSV را اینجا جای‌گذاری کنید', 'woo-quick-price-editor') . '</strong></label><br>';
        echo '<textarea id="wcqpe-csv-text" name="csv_text" rows="8" class="large-text code" dir="ltr" placeholder="product_id,variation_id,sku,regular_price,sale_price"></textarea></p>';
        echo '<p><button class="button button-primary" type="submit">' . esc_html__('ساخت پیش‌نمایش (بدون تغییر قیمت)', 'woo-quick-price-editor') . '</button></p>';
        echo '</form></section>';

        $stored = get_transient(self::PREVIEW_PREFIX . get_current_user_id());
        if (is_array($stored)) {
            if ((time() - (int) ($stored['created_at'] ?? 0)) > self::PREVIEW_TTL) {
                delete_transient(self::PREVIEW_PREFIX . get_current_user_id());
            } elseif (isset($stored['plan']) && is_array($stored['plan'])) {
                self::renderPreview($stored);
            }
        }
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $stored
     */
    private static function renderPreview(array $stored): void
    {
        $plan = $stored['plan'];
        $items = is_array($plan['items'] ?? null) ? $plan['items'] : [];
        $notes = is_array($plan['notes'] ?? null) ? $plan['notes'] : [];
        $counts = self::planCounts($plan);
        echo '<section class="wcqpe-panel wcqpe-preview" id="wcqpe-import-preview"><h2>' . esc_html__('پیش‌نمایش ورود CSV', 'woo-quick-price-editor') . '</h2>';
        echo '<p class="wcqpe-meta">' . esc_html(sprintf(
            /* translators: 1: total rows, 2: pending, 3: conflict, 4: skipped rows. */
            __('ردیف‌های خوانده‌شده: %1$d · قابل اعمال: %2$d · تعارض: %3$d · ردیف ردشده: %4$d', 'woo-quick-price-editor'),
            (int) ($plan['total_rows'] ?? 0),
            $counts['pending'],
            $counts['conflict'],
            (int) ($plan['skipped_rows'] ?? 0)
        )) . '</p>';
        if ($notes !== []) {
            echo '<details class="wcqpe-notes"><summary>' . esc_html(sprintf(/* translators: %d: note count. */ __('ردشده‌ها و توضیحات (%d)', 'woo-quick-price-editor'), count($notes))) . '</summary><ul>';
            foreach (array_slice($notes, 0, 100) as $note) {
                echo '<li>' . esc_html((string) $note) . '</li>';
            }
            echo '</ul></details>';
        }
        echo '<div class="wcqpe-table-wrap"><table class="widefat striped wcqpe-table"><thead><tr>';
        echo '<th>' . esc_html__('محصول / تنوع', 'woo-quick-price-editor') . '</th><th>' . esc_html__('فیلد', 'woo-quick-price-editor') . '</th><th>' . esc_html__('قبل', 'woo-quick-price-editor') . '</th><th>' . esc_html__('بعد', 'woo-quick-price-editor') . '</th><th>' . esc_html__('وضعیت', 'woo-quick-price-editor') . '</th><th>' . esc_html__('پیام', 'woo-quick-price-editor') . '</th>';
        echo '</tr></thead><tbody>';
        $totalItems = count($items);
        $perPage = 200;
        $previewPage = isset($_GET['ppage']) ? max(1, (int) $_GET['ppage']) : 1;
        $previewPages = max(1, (int) ceil($totalItems / $perPage));
        $previewPage = min($previewPage, $previewPages);
        $offset = ($previewPage - 1) * $perPage;
        foreach (array_slice($items, $offset, $perPage) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $productId = (int) ($item['product_id'] ?? 0);
            $variationId = (int) ($item['variation_id'] ?? 0);
            $field = (string) ($item['field'] ?? 'regular_price');
            $before = is_array($item['before'] ?? null) ? $item['before'] : [];
            $after = is_array($item['after'] ?? null) ? $item['after'] : [];
            echo '<tr>';
            echo '<td><strong>' . esc_html(Products::label($productId, $variationId)) . '</strong><br><small dir="ltr">#' . esc_html((string) $productId) . ($variationId > 0 ? ' / #' . esc_html((string) $variationId) : '') . '</small></td>';
            echo '<td>' . esc_html(Pricing::fieldLabel($field)) . '</td>';
            echo '<td>' . esc_html(Admin::money((string) ($before[$field] ?? ''))) . '</td>';
            echo '<td><strong>' . esc_html(Admin::money((string) ($after[$field] ?? ''))) . '</strong></td>';
            echo '<td>' . wp_kses_post(Admin::itemBadge((string) ($item['item_status'] ?? 'pending'))) . '</td>';
            echo '<td><small class="wcqpe-error-text">' . esc_html((string) ($item['error'] ?? '')) . '</small></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if ($previewPages > 1) {
            echo '<p class="wcqpe-muted">' . esc_html(Admin::faDigits(sprintf(
                /* translators: 1: first row on page, 2: last row on page, 3: total rows. */
                __('نمایش %1$d تا %2$d از %3$d مورد؛ برای دیدن بقیه صفحه‌ها را ورق بزنید (همه موارد در پیش‌نمایش و عملیات لحاظ می‌شوند).', 'woo-quick-price-editor'),
                $offset + 1,
                min($offset + $perPage, $totalItems),
                $totalItems
            ))) . '</p>';
            Admin::renderPagination($previewPage, $previewPages, $totalItems, [
                'page' => 'wcqpe-import',
                'preview' => '1',
            ], 'ppage');
        }
        if ($counts['pending'] > 0) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-apply-form">';
            echo '<input type="hidden" name="action" value="wcqpe_import_apply">';
            echo '<input type="hidden" name="preview_token" value="' . esc_attr((string) $stored['token']) . '">';
            Admin::nonceField('wcqpe_import_apply');
            echo '<label class="wcqpe-confirm-line"><input type="checkbox" name="confirm_import" value="1" required> ' . esc_html__('تأیید می‌کنم قیمت‌های این پیش‌نمایش در پس‌زمینه اعمال شوند.', 'woo-quick-price-editor') . '</label> ';
            echo '<button class="button button-primary" type="submit" data-confirm="' . esc_attr__('تغییرات این پیش‌نمایش ورود CSV اعمال شود؟', 'woo-quick-price-editor') . '">' . esc_html__('تأیید و اجرای ورود CSV', 'woo-quick-price-editor') . '</button>';
            echo '<p class="wcqpe-muted">' . esc_html__('پیش‌نمایش تا ۱۵ دقیقه معتبر است. اگر قیمت محصولی تا زمان اجرا تغییر کند، آن مورد به‌عنوان تعارض ثبت و بدون بازنویسی رد می‌شود.', 'woo-quick-price-editor') . '</p>';
            echo '</form>';
        } else {
            echo '<p class="wcqpe-warning">' . esc_html__('مورد قابل اعمالی وجود ندارد؛ ردیف‌های ردشده را ببینید و CSV را اصلاح کنید.', 'woo-quick-price-editor') . '</p>';
        }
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
