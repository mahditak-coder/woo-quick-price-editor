<?php
/**
 * Quick price editor admin page: searchable/filterable list with inline
 * regular and sale price inputs, plus a focused single-product/variation view.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Quick
{
    public static function registerHooks(): void
    {
        add_action('admin_post_wcqpe_quick_save', [self::class, 'handleSave']);
    }

    public static function handleSave(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_quick_save');
        $rows = [];
        $posted = $_POST['rows'] ?? [];
        if (is_array($posted)) {
            foreach (array_slice($posted, 0, 500) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $clean = [];
                foreach (['product_id', 'variation_id', 'regular_price', 'sale_price', 'original_regular', 'original_sale'] as $key) {
                    $value = $row[$key] ?? '';
                    $clean[$key] = is_scalar($value) ? trim((string) wp_unslash((string) $value)) : '';
                }
                $rows[] = $clean;
            }
        }
        $result = Quick_Edit::save($rows, get_current_user_id());
        $summary = sprintf(
            /* translators: 1: saved products, 2: changed fields, 3: unchanged, 4: conflicts, 5: failed. */
            __('ویرایش سریع انجام شد: %1$d محصول ذخیره شد (%2$d فیلد)، %3$d بدون تغییر، %4$d تعارض (ذخیره نشد)، %5$d ناموفق.', 'woo-quick-price-editor'),
            $result['saved'],
            $result['fields'],
            $result['unchanged'],
            $result['conflicts'],
            $result['failed']
        );
        if ($result['messages'] !== []) {
            $summary .= ' ' . implode(' | ', array_slice($result['messages'], 0, 8));
        }
        $type = ($result['conflicts'] > 0 || $result['failed'] > 0) ? ($result['saved'] > 0 ? 'warning' : 'error') : ($result['saved'] > 0 ? 'success' : 'info');
        Admin::flash($type, $summary);

        $focus = max(0, (int) Admin::scalarInput($_POST, 'focus_product', '0'));
        $args = $focus > 0 ? ['focus' => (string) $focus] : [];
        foreach (['s', 'type', 'cat', 'tag', 'brand', 'attr', 'stock', 'min_price', 'max_price', 'paged'] as $key) {
            $value = Admin::scalarInput($_POST, 'return_' . $key);
            if ($value !== '') {
                $args[$key] = $value;
            }
        }
        Admin::redirect('wcqpe-quick', $args);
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
        $focus = max(0, (int) Admin::scalarInput($_GET, 'focus', '0'));
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        echo '<div class="wrap wcqpe-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('ویرایش سریع قیمت', 'woo-quick-price-editor'),
            __('قیمت عادی و فروش را مستقیم در جدول تغییر دهید و یک‌جا ذخیره کنید. هر تغییر با مقدار قبلی مقایسه می‌شود؛ اگر قیمت از زمان بارگذاری صفحه عوض شده باشد یا عملیات گروهی فعالی روی محصول باشد، تغییر ذخیره نمی‌شود و پیام می‌گیرید. همه تغییرات در تاریخچه ثبت می‌شوند.', 'woo-quick-price-editor')
        );

        if ($focus > 0) {
            self::renderFocus($focus, $filters);
            echo '</div>';
            return;
        }

        $list = Products::listForAdmin($filters, $paged, 50);
        echo '<section class="wcqpe-panel"><h2>' . esc_html__('جست‌وجو و فیلتر محصولات', 'woo-quick-price-editor') . '</h2>';
        Admin::renderFilterBar($filters, 'wcqpe-quick', 'wcqpe-quick');
        echo '</section>';

        echo '<section class="wcqpe-panel"><h2>' . esc_html__('ویرایش قیمت‌ها', 'woo-quick-price-editor') . '</h2>';
        echo '<p class="wcqpe-meta">' . esc_html(Admin::faDigits(sprintf(
            /* translators: %d: total matching products. */
            __('%d محصول مطابق فیلتر پیدا شد.', 'woo-quick-price-editor'),
            (int) $list['total']
        ))) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-wcqpe-quick-form>';
        echo '<input type="hidden" name="action" value="wcqpe_quick_save">';
        Admin::nonceField('wcqpe_quick_save');
        echo '<input type="hidden" name="focus_product" value="0">';
        foreach (array_merge(['s' => $filters['search'], 'type' => $filters['type'], 'cat' => (string) $filters['cat'], 'tag' => (string) $filters['tag'], 'brand' => (string) $filters['brand'], 'attr' => $filters['attr'], 'stock' => $filters['stock'], 'min_price' => $filters['min_price'], 'max_price' => $filters['max_price']], ['paged' => (string) $paged]) as $key => $value) {
            echo '<input type="hidden" name="return_' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
        }
        self::renderRowsTable($list['items']);
        echo '<p><button class="button button-primary" type="submit" data-confirm="' . esc_attr__('تغییرات قیمت این جدول ذخیره شود؟', 'woo-quick-price-editor') . '">' . esc_html__('ذخیره تغییرات', 'woo-quick-price-editor') . '</button> ';
        echo '<span class="wcqpe-muted">' . esc_html__('فقط ردیف‌هایی که مقدارشان را عوض کرده‌اید ذخیره می‌شوند. برای حذف قیمت فروش، کادر آن را خالی کنید.', 'woo-quick-price-editor') . '</span></p>';
        echo '</form>';
        $pageArgs = array_merge(['page' => 'wcqpe-quick'], Admin::filterQueryArgs($filters));
        Admin::renderPagination((int) $list['page'], (int) $list['pages'], (int) $list['total'], $pageArgs);
        echo '</section></div>';
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private static function renderRowsTable(array $items): void
    {
        echo '<div class="wcqpe-table-wrap"><table class="widefat striped wcqpe-table wcqpe-quick-table"><thead><tr>';
        echo '<th>' . esc_html__('محصول / تنوع', 'woo-quick-price-editor') . '</th><th>' . esc_html__('قیمت عادی', 'woo-quick-price-editor') . '</th><th>' . esc_html__('قیمت فروش', 'woo-quick-price-editor') . '</th><th>' . esc_html__('وضعیت فعلی', 'woo-quick-price-editor') . '</th>';
        echo '</tr></thead><tbody>';
        if ($items === []) {
            echo '<tr><td colspan="4" class="wcqpe-muted">' . esc_html__('محصولی با این فیلتر پیدا نشد.', 'woo-quick-price-editor') . '</td></tr>';
        }
        foreach ($items as $item) {
            $id = (int) ($item['id'] ?? 0);
            $isVariable = (string) ($item['type'] ?? '') === 'variable';
            echo '<tr>';
            echo '<td><strong>' . esc_html((string) ($item['name'] ?? '')) . '</strong><br><small>#' . esc_html((string) $id) . ((string) ($item['sku'] ?? '') !== '' ? ' · ' . esc_html__('SKU:', 'woo-quick-price-editor') . ' ' . esc_html((string) $item['sku']) : '') . '</small></td>';
            if ($isVariable) {
                echo '<td dir="ltr">' . esc_html(Admin::money((string) ($item['regular_price'] ?? ''))) . '</td>';
                echo '<td dir="ltr">' . esc_html(Admin::money((string) ($item['sale_price'] ?? ''))) . '</td>';
                echo '<td><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=wcqpe-quick&focus=' . $id)) . '">' . esc_html__('ویرایش تنوع‌ها', 'woo-quick-price-editor') . '</a></td>';
            } else {
                self::renderInputRow([
                    'product_id' => $id,
                    'variation_id' => 0,
                    'regular_price' => (string) ($item['regular_price'] ?? ''),
                    'sale_price' => (string) ($item['sale_price'] ?? ''),
                ]);
                echo '<td>' . esc_html(Admin::money((string) ($item['price'] ?? ''))) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function renderInputRow(array $row): void
    {
        $productId = (int) ($row['product_id'] ?? 0);
        $variationId = (int) ($row['variation_id'] ?? 0);
        $index = $productId . '_' . $variationId;
        $regularValue = (string) ($row['regular_price'] ?? '');
        $saleValue = (string) ($row['sale_price'] ?? '');
        echo '<td dir="ltr"><input type="hidden" name="rows[' . esc_attr($index) . '][product_id]" value="' . esc_attr((string) $productId) . '">';
        echo '<input type="hidden" name="rows[' . esc_attr($index) . '][variation_id]" value="' . esc_attr((string) $variationId) . '">';
        echo '<input type="hidden" name="rows[' . esc_attr($index) . '][original_regular]" value="' . esc_attr($regularValue) . '">';
        echo '<input type="text" inputmode="decimal" class="wcqpe-price-input" name="rows[' . esc_attr($index) . '][regular_price]" value="' . esc_attr($regularValue) . '" data-wcqpe-orig="' . esc_attr($regularValue) . '" aria-label="' . esc_attr__('قیمت عادی', 'woo-quick-price-editor') . '"></td>';
        echo '<td dir="ltr"><input type="hidden" name="rows[' . esc_attr($index) . '][original_sale]" value="' . esc_attr($saleValue) . '">';
        echo '<input type="text" inputmode="decimal" class="wcqpe-price-input" name="rows[' . esc_attr($index) . '][sale_price]" value="' . esc_attr($saleValue) . '" data-wcqpe-orig="' . esc_attr($saleValue) . '" placeholder="' . esc_attr__('بدون فروش ویژه', 'woo-quick-price-editor') . '" aria-label="' . esc_attr__('قیمت فروش', 'woo-quick-price-editor') . '">';
        $saleFrom = (string) ($row['sale_from'] ?? '');
        $saleTo = (string) ($row['sale_to'] ?? '');
        if ($saleFrom !== '' || $saleTo !== '') {
            $expired = $saleTo !== '' && strtotime($saleTo . ' UTC') !== false && strtotime($saleTo . ' UTC') < time();
            $schedule = sprintf(
                /* translators: 1: sale start (UTC), 2: sale end (UTC). */
                __('تخفیف زمان‌بندی‌شده: از %1$s تا %2$s (UTC)', 'woo-quick-price-editor'),
                $saleFrom !== '' ? $saleFrom : '—',
                $saleTo !== '' ? $saleTo : '—'
            );
            if ($expired) {
                $schedule .= ' — ' . __('این بازه منقضی شده و قیمت فروش اکنون در فروشگاه اعمال نمی‌شود.', 'woo-quick-price-editor');
            }
            echo '<br><small class="wcqpe-sale-schedule' . ($expired ? ' wcqpe-warning' : '') . '" dir="auto">' . esc_html($schedule) . '</small>';
        }
        echo '</td>';
    }

    /**
     * Focused view for one simple product or all variations of a variable one,
     * or a single variation when `variation` is present in the URL.
     *
     * @param array<string, mixed> $filters
     */
    private static function renderFocus(int $productId, array $filters): void
    {
        $variationId = max(0, (int) Admin::scalarInput($_GET, 'variation', '0'));
        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=wcqpe-quick&' . http_build_query(array_merge(['page' => 'wcqpe-quick'], Admin::filterQueryArgs($filters))))) . '">' . esc_html__('بازگشت به جست‌وجو و فیلتر محصولات', 'woo-quick-price-editor') . '</a></p>';
        $rows = [];
        if ($variationId > 0) {
            $row = Quick_Edit::rowFor($productId, $variationId);
            if ($row !== null) {
                $rows[] = $row;
            }
        } else {
            $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
            if ($product instanceof \WC_Product) {
                if ($product->is_type('variable')) {
                    foreach (array_map('intval', $product->get_children()) as $childId) {
                        $row = Quick_Edit::rowFor($productId, $childId);
                        if ($row !== null) {
                            $rows[] = $row;
                        }
                    }
                } elseif ($product->is_type('simple')) {
                    $row = Quick_Edit::rowFor($productId, 0);
                    if ($row !== null) {
                        $rows[] = $row;
                    }
                }
            }
        }
        echo '<section class="wcqpe-panel"><h2>' . esc_html__('ویرایش قیمت‌های محصول', 'woo-quick-price-editor') . '</h2>';
        if ($rows === []) {
            echo '<p class="wcqpe-warning">' . esc_html__('محصول یا تنوعی با این شناسه پیدا نشد.', 'woo-quick-price-editor') . '</p></section>';
            return;
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-wcqpe-quick-form>';
        echo '<input type="hidden" name="action" value="wcqpe_quick_save">';
        Admin::nonceField('wcqpe_quick_save');
        echo '<input type="hidden" name="focus_product" value="' . esc_attr((string) $productId) . '">';
        echo '<div class="wcqpe-table-wrap"><table class="widefat striped wcqpe-table wcqpe-quick-table"><thead><tr>';
        echo '<th>' . esc_html__('محصول / تنوع', 'woo-quick-price-editor') . '</th><th>' . esc_html__('قیمت عادی', 'woo-quick-price-editor') . '</th><th>' . esc_html__('قیمت فروش', 'woo-quick-price-editor') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $vid = (int) $row['variation_id'];
            echo '<tr><td><strong>' . esc_html((string) $row['name']) . '</strong><br><small dir="ltr">#' . esc_html((string) $row['product_id']) . ($vid > 0 ? ' / #' . esc_html((string) $vid) : '') . '</small></td>';
            self::renderInputRow($row);
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        echo '<p><button class="button button-primary" type="submit" data-confirm="' . esc_attr__('تغییرات قیمت ذخیره شود؟', 'woo-quick-price-editor') . '">' . esc_html__('ذخیره تغییرات', 'woo-quick-price-editor') . '</button></p>';
        echo '</form></section>';
    }
}
