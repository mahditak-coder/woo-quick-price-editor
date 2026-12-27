<?php
/**
 * Bulk pricing admin page: product selection, preview with token, apply and
 * AJAX product quick search.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Bulk
{
    public const TRANSIENT_PREFIX = 'wcqpe_bulk_preview_';
    private const PREVIEW_TTL = 900;

    public static function registerHooks(): void
    {
        add_action('admin_post_wcqpe_preview_bulk', [self::class, 'handlePreview']);
        add_action('admin_post_wcqpe_apply_bulk', [self::class, 'handleApply']);
        add_action('wp_ajax_wcqpe_product_search', [self::class, 'ajaxProductSearch']);
    }

    public static function handlePreview(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_preview_bulk');
        $ruleInput = Admin::ruleFromRequest($_POST);
        $capError = Admin::percentCapError($ruleInput);
        if ($capError !== null) {
            Admin::flash('error', $capError);
            Admin::redirect('wcqpe-bulk');
        }
        $ids = Admin::collectSelectedIds($_POST);
        if (count($ids) > Products::MAX_SELECTION) {
            Admin::flash('error', sprintf(
                /* translators: 1: selected product count, 2: maximum allowed selection. */
                __('تعداد محصولات انتخاب‌شده (%1$d) بیش از سقف مجاز (%2$d) است؛ فیلتر را محدودتر کنید یا انتخاب را به چند بخش تقسیم کنید.', 'woo-quick-price-editor'),
                count($ids),
                Products::MAX_SELECTION
            ));
            Admin::redirect('wcqpe-bulk');
        }
        $plan = Operations::buildBulkPlan($ids, $ruleInput, Admin::decreaseCap());
        if (empty($plan['ok'])) {
            Admin::flash('error', (string) ($plan['error'] ?? __('ساخت پیش‌نمایش ناموفق بود.', 'woo-quick-price-editor')));
            Admin::redirect('wcqpe-bulk');
        }
        $preview = [
            'token' => wp_generate_password(32, false, false),
            'plan' => $plan,
            'created_at' => time(),
        ];
        set_transient(self::TRANSIENT_PREFIX . get_current_user_id(), $preview, self::PREVIEW_TTL);
        $pending = 0;
        $conflicts = 0;
        foreach ((array) ($plan['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['item_status'] ?? '') === 'pending') {
                $pending++;
            } elseif (($item['item_status'] ?? '') === 'conflict') {
                $conflicts++;
            }
        }
        if ($pending === 0) {
            Admin::flash('warning', __('پیش‌نمایش آماده شد، اما هیچ مورد قابل اعمالی وجود ندارد؛ وضعیت‌ها و خطاها را بررسی کنید.', 'woo-quick-price-editor'));
        } elseif ($conflicts > 0) {
            Admin::flash('warning', sprintf(
                /* translators: %d: conflict count. */
                __('پیش‌نمایش آماده شد؛ %d مورد تعارض دارد و اعمال نمی‌شود.', 'woo-quick-price-editor'),
                $conflicts
            ));
        } else {
            Admin::flash('success', __('پیش‌نمایش کامل آماده شد؛ پیش از اعمال، مقادیر قبل/بعد را بررسی کنید.', 'woo-quick-price-editor'));
        }
        Admin::redirect('wcqpe-bulk', ['preview' => '1']);
    }

    public static function handleApply(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_apply_bulk');
        $key = self::TRANSIENT_PREFIX . get_current_user_id();
        $preview = get_transient($key);
        $token = Admin::scalarInput($_POST, 'preview_token');
        if (!is_array($preview) || !isset($preview['plan']) || !is_array($preview['plan']) || empty($preview['token'])) {
            Admin::flash('error', __('پیش‌نمایش معتبر یا منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-bulk');
        }
        if ($token === '' || !hash_equals((string) $preview['token'], $token)) {
            Admin::flash('error', __('توکن پیش‌نمایش معتبر نیست؛ دوباره پیش‌نمایش بگیرید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-bulk');
        }
        if ((time() - (int) ($preview['created_at'] ?? 0)) > self::PREVIEW_TTL) {
            delete_transient($key);
            Admin::flash('error', __('پیش‌نمایش منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-bulk');
        }
        $plan = $preview['plan'];
        $pending = 0;
        $terminal = 0;
        foreach ((array) ($plan['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['item_status'] ?? '') === 'pending') {
                $pending++;
            } elseif (in_array((string) ($item['item_status'] ?? ''), ['skipped', 'conflict', 'failed'], true)) {
                $terminal++;
            }
        }
        if ($pending === 0) {
            delete_transient($key);
            Admin::flash('error', __('هیچ مورد قابل اعمالی در پیش‌نمایش وجود ندارد؛ عملیاتی ایجاد نشد.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe-bulk');
        }
        $result = Operations::createFromBulkPlan($plan, get_current_user_id());
        delete_transient($key);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('ایجاد عملیات ناموفق بود.', 'woo-quick-price-editor')));
            Admin::redirect('wcqpe-bulk');
        }
        $operationId = (int) ($result['id'] ?? 0);
        $message = sprintf(
            /* translators: 1: operation ID, 2: pending count, 3: skipped/conflict count. */
            __('عملیات قیمت‌گذاری گروهی #%1$d ایجاد شد و در پس‌زمینه به‌صورت دسته‌ای اجرا می‌شود (%2$d مورد در انتظار، %3$d مورد رد/متعارض).', 'woo-quick-price-editor'),
            $operationId,
            $pending,
            $terminal
        );
        Admin::flash($terminal > 0 ? 'warning' : 'success', $message);
        Admin::redirect('wcqpe-reports', ['operation_id' => $operationId]);
    }

    public static function ajaxProductSearch(): void
    {
        check_ajax_referer('wcqpe_product_search', 'nonce');
        if (!current_user_can(Admin::CAP_PRICING)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست.', 'woo-quick-price-editor')], 403);
        }
        $term = trim(sanitize_text_field(Admin::scalarInput($_REQUEST, 'term')));
        if ($term === '' || mb_strlen($term) > 100) {
            wp_send_json_success(['items' => []]);
        }
        $items = [];
        foreach (Products::search($term, 20) as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'type' => (string) $row['type'],
                'price' => (string) $row['price'],
                'regular_price' => (string) $row['regular_price'],
                'sale_price' => (string) $row['sale_price'],
            ];
        }
        wp_send_json_success(['items' => $items]);
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PRICING);
        $filters = Products::normalizeFilters([
            'search' => Admin::scalarInput($_GET, 's'),
            'type' => Admin::scalarInput($_GET, 'type', 'all'),
            'cat' => Admin::scalarInput($_GET, 'cat', '0'),
            'tag' => Admin::scalarInput($_GET, 'tag', '0'),
            'brand' => Admin::scalarInput($_GET, 'brand', '0'),
            'attr' => Admin::scalarInput($_GET, 'attr'),
            'stock' => Admin::scalarInput($_GET, 'stock'),
            'min_price' => Admin::scalarInput($_GET, 'min_price'),
            'max_price' => Admin::scalarInput($_GET, 'max_price'),
        ]);
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $list = Products::listForAdmin($filters, $paged, 20);

        echo '<div class="wrap wcqpe-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('قیمت‌گذاری گروهی', 'woo-quick-price-editor'),
            __('محصولات ساده و متغیر را انتخاب کنید، پیش‌نمایش کامل بگیرید و سپس عملیات دسته‌ای را در پس‌زمینه اجرا کنید. هیچ تغییری بدون پیش‌نمایش اعمال نمی‌شود.', 'woo-quick-price-editor')
        );
        if (!Plugin::asAvailable()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('زمان‌بند Action Scheduler در دسترس نیست؛ پیش‌نمایش کار می‌کند اما ایجاد عملیات برای جلوگیری از پردازش سنگین در درخواست عادی غیرفعال است.', 'woo-quick-price-editor') . '</p></div>';
        }
        echo '<section class="wcqpe-panel"><h2>' . esc_html__('مرحله ۱: انتخاب محصولات', 'woo-quick-price-editor') . '</h2>';
        Admin::renderFilterBar($filters, 'wcqpe-bulk', 'wcqpe-bulk');
        echo '</section>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-panel wcqpe-form" data-wcqpe-bulk-form>';
        echo '<input type="hidden" name="action" value="wcqpe_preview_bulk">';
        Admin::nonceField('wcqpe_preview_bulk');
        echo '<h2>' . esc_html__('مرحله ۲: انتخاب و قاعده قیمت‌گذاری', 'woo-quick-price-editor') . '</h2>';
        Admin::filterSelectionFields($filters);
        Admin::renderQuickSearch([]);
        Admin::renderProductPicker($list, 'wcqpe-bulk', $filters);
        echo '<h3>' . esc_html__('قاعده قیمت‌گذاری', 'woo-quick-price-editor') . '</h3>';
        Admin::renderRuleFields();
        echo '<p class="wcqpe-muted">' . esc_html__('قیمت‌ها با دقت ارز فروشگاه گرد می‌شوند. کاهش/افزایش درصدی روی مقدار فعلی همان فیلد اعمال می‌شود؛ «تنظیم مقدار ثابت» مقدار را جایگزین می‌کند. با «رند کردن» می‌توانید قیمت جدید را به عدد راحت (مثل نزدیک‌ترین ۱٬۰۰۰ یا پایان ۹۹۹) برسانید. قیمت فروش باید کمتر از قیمت عادی باشد.', 'woo-quick-price-editor') . '</p>';
        echo '<p><button class="button button-primary" type="submit">' . esc_html__('ساخت پیش‌نمایش (بدون تغییر قیمت)', 'woo-quick-price-editor') . '</button></p>';
        echo '</form>';

        $preview = get_transient(self::TRANSIENT_PREFIX . get_current_user_id());
        if (is_array($preview) && isset($preview['plan']) && is_array($preview['plan'])) {
            if ((time() - (int) ($preview['created_at'] ?? 0)) > self::PREVIEW_TTL) {
                delete_transient(self::TRANSIENT_PREFIX . get_current_user_id());
            } else {
                self::renderPreview($preview);
            }
        }
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $preview
     */
    private static function renderPreview(array $preview): void
    {
        $plan = $preview['plan'];
        $rule = is_array($plan['rule'] ?? null) ? $plan['rule'] : [];
        $field = (string) ($rule['field'] ?? 'regular_price');
        $items = is_array($plan['items'] ?? null) ? $plan['items'] : [];
        $pending = 0;
        $conflict = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($items as $item) {
            $status = is_array($item) ? (string) ($item['item_status'] ?? '') : '';
            if ($status === 'pending') {
                $pending++;
            } elseif ($status === 'conflict') {
                $conflict++;
            } elseif ($status === 'skipped') {
                $skipped++;
            } elseif ($status === 'failed') {
                $failed++;
            }
        }
        $totalItems = count($items);
        $minAfter = null;
        $maxAfter = null;
        foreach ($items as $item) {
            if (!is_array($item) || ($item['item_status'] ?? '') !== 'pending') {
                continue;
            }
            $after = is_array($item['after'] ?? null) ? $item['after'] : [];
            $value = (string) ($item['field'] ?? $field);
            $newValue = $after[$value] ?? '';
            if ($newValue === '' || !is_numeric($newValue)) {
                continue;
            }
            $number = (float) $newValue;
            $minAfter = $minAfter === null ? $number : min($minAfter, $number);
            $maxAfter = $maxAfter === null ? $number : max($maxAfter, $number);
        }
        $perPage = 200;
        $previewPage = isset($_GET['ppage']) ? max(1, (int) $_GET['ppage']) : 1;
        $previewPages = max(1, (int) ceil($totalItems / $perPage));
        $previewPage = min($previewPage, $previewPages);
        $offset = ($previewPage - 1) * $perPage;
        $pageItems = array_slice($items, $offset, $perPage);
        echo '<section class="wcqpe-panel wcqpe-preview" id="wcqpe-bulk-preview"><h2>' . esc_html__('پیش‌نمایش کامل عملیات', 'woo-quick-price-editor') . '</h2>';
        echo '<p class="wcqpe-preview-total"><strong>' . esc_html(Admin::faDigits(sprintf(
            /* translators: 1: total item count, 2: pending count. */
            __('مجموع اقلام پیش‌نمایش: %1$d قلم · قابل اعمال: %2$d قلم', 'woo-quick-price-editor'),
            $totalItems,
            $pending
        ))) . '</strong></p>';
        echo '<p class="wcqpe-meta">' . esc_html(sprintf(
            /* translators: 1: rule summary, 2: pending count, 3: skipped count, 4: conflict count, 5: failed count. */
            __('قاعده: %1$s · در انتظار اعمال: %2$d · ردشده: %3$d · تعارض: %4$d · ناموفق: %5$d', 'woo-quick-price-editor'),
            Pricing::ruleSummary($rule),
            $pending,
            $skipped,
            $conflict,
            $failed
        )) . '</p>';
        if ($minAfter !== null && $maxAfter !== null) {
            echo '<p class="wcqpe-meta">' . esc_html(sprintf(
                /* translators: 1: minimum new price, 2: maximum new price. */
                __('کمینه قیمت جدید: %1$s · بیشینه قیمت جدید: %2$s', 'woo-quick-price-editor'),
                Admin::money((string) $minAfter),
                Admin::money((string) $maxAfter)
            )) . '</p>';
        }
        $selectedSkipped = is_array($plan['skipped'] ?? null) ? $plan['skipped'] : [];
        if ($selectedSkipped !== []) {
            $reasons = [];
            foreach (array_slice($selectedSkipped, 0, 20) as $skip) {
                if (is_array($skip)) {
                    $reasons[] = sprintf(
                        /* translators: 1: selected ID, 2: reason. */
                        __('#%1$d: %2$s', 'woo-quick-price-editor'),
                        (int) ($skip['id'] ?? 0),
                        (string) ($skip['reason'] ?? '')
                    );
                }
            }
            echo '<p class="wcqpe-warning">' . esc_html__('انتخاب‌های ردشده: ', 'woo-quick-price-editor') . esc_html(implode(' | ', $reasons)) . '</p>';
        }
        if ($conflict > 0) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('موارد متعارض هرگز بازنویسی نمی‌شوند و در عملیات به‌عنوان تعارض ثبت می‌شوند؛ برای بررسی علت، ستون خطا را ببینید.', 'woo-quick-price-editor') . '</p></div>';
        }
        echo '<div class="wcqpe-table-wrap"><table class="widefat striped wcqpe-table"><thead><tr>';
        echo '<th>' . esc_html__('محصول / تنوع', 'woo-quick-price-editor') . '</th><th>' . esc_html__('فیلد', 'woo-quick-price-editor') . '</th><th>' . esc_html__('قبل', 'woo-quick-price-editor') . '</th><th>' . esc_html__('بعد', 'woo-quick-price-editor') . '</th><th>' . esc_html__('وضعیت', 'woo-quick-price-editor') . '</th><th>' . esc_html__('پیام', 'woo-quick-price-editor') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($pageItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $productId = (int) ($item['product_id'] ?? 0);
            $variationId = (int) ($item['variation_id'] ?? 0);
            $itemField = (string) ($item['field'] ?? $field);
            $before = is_array($item['before'] ?? null) ? $item['before'] : [];
            $after = is_array($item['after'] ?? null) ? $item['after'] : [];
            $oldValue = (string) ($before[$itemField] ?? '');
            $newValue = (string) ($after[$itemField] ?? '');
            echo '<tr>';
            echo '<td><strong>' . esc_html(Products::label($productId, $variationId)) . '</strong><br><small dir="ltr">#' . esc_html((string) $productId) . ($variationId > 0 ? ' / #' . esc_html((string) $variationId) : '') . '</small></td>';
            echo '<td>' . esc_html(Pricing::fieldLabel($itemField)) . '</td>';
            echo '<td>' . esc_html(Admin::money($oldValue)) . '</td>';
            echo '<td><strong>' . esc_html(Admin::money($newValue)) . '</strong></td>';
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
                'page' => 'wcqpe-bulk',
                'preview' => '1',
            ], 'ppage');
        }
        if ($pending > 0) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-apply-form">';
            echo '<input type="hidden" name="action" value="wcqpe_apply_bulk">';
            echo '<input type="hidden" name="preview_token" value="' . esc_attr((string) $preview['token']) . '">';
            Admin::nonceField('wcqpe_apply_bulk');
            echo '<p><button class="button button-primary" type="submit" data-confirm="' . esc_attr__('عملیات گروهی قیمت‌گذاری با همین پیش‌نمایش در پس‌زمینه اجرا شود؟', 'woo-quick-price-editor') . '">' . esc_html__('تأیید و اجرای عملیات گروهی', 'woo-quick-price-editor') . '</button></p>';
            echo '<p class="wcqpe-muted">' . esc_html__('پیش‌نمایش تا ۱۵ دقیقه معتبر است. اگر قیمت محصولی تا زمان اجرا تغییر کند، آن مورد به‌عنوان تعارض ثبت و بدون بازنویسی رد می‌شود.', 'woo-quick-price-editor') . '</p>';
            echo '</form>';
        } else {
            echo '<p class="wcqpe-warning">' . esc_html__('موردی برای اعمال وجود ندارد؛ پیش‌نمایش جدید با انتخاب یا قاعده دیگر بگیرید.', 'woo-quick-price-editor') . '</p>';
        }
        echo '</section>';
    }
}
