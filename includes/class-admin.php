<?php
/**
 * Admin bootstrap, shared guards, nonce/capability helpers and UI helpers.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin
{
    public const CAP_PRICING = 'wcqpe_manage_pricing';
    public const CAP_RESTORE = 'wcqpe_restore_prices';
    public const NONCE = '_wcqpe_nonce';
    /**
     * Admin pages with translated titles and required capabilities.
     *
     * @return array<string, array{0:string, 1:string}>
     */
    public static function pages(): array
    {
        return [
            'wcqpe' => [__('داشبورد قیمت', 'woo-quick-price-editor'), 'wcqpe_manage_pricing'],
            'wcqpe-quick' => [__('ویرایش سریع قیمت', 'woo-quick-price-editor'), 'wcqpe_manage_pricing'],
            'wcqpe-bulk' => [__('قیمت‌گذاری گروهی', 'woo-quick-price-editor'), 'wcqpe_manage_pricing'],
            'wcqpe-import' => [__('ورود و خروج CSV', 'woo-quick-price-editor'), 'wcqpe_manage_pricing'],
            'wcqpe-history' => [__('تاریخچه قیمت', 'woo-quick-price-editor'), 'wcqpe_manage_pricing'],
            'wcqpe-reports' => [__('گزارش عملیات', 'woo-quick-price-editor'), 'wcqpe_manage_pricing'],
        ];
    }

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        Admin_Quick::registerHooks();
        Admin_Bulk::registerHooks();
        Admin_Import::registerHooks();
        Admin_History::registerHooks();
        Admin_Reports::registerHooks();
        Admin_Dashboard::registerHooks();
    }

    public static function menu(): void
    {
        $pages = self::pages();
        $main = $pages['wcqpe'];
        add_menu_page(
            $main[0],
            __('ویرایشگر قیمت', 'woo-quick-price-editor'),
            $main[1],
            'wcqpe',
            [Admin_Dashboard::class, 'render'],
            'dashicons-tag',
            56
        );
        foreach ($pages as $slug => [$title, $cap]) {
            if ($slug === 'wcqpe') {
                continue;
            }
            add_submenu_page('wcqpe', $title, $title, $cap, $slug, self::renderer($slug));
        }
    }

    /**
     * @return callable
     */
    private static function renderer(string $slug): callable
    {
        return match ($slug) {
            'wcqpe-quick' => [Admin_Quick::class, 'render'],
            'wcqpe-bulk' => [Admin_Bulk::class, 'render'],
            'wcqpe-import' => [Admin_Import::class, 'render'],
            'wcqpe-history' => [Admin_History::class, 'render'],
            'wcqpe-reports' => [Admin_Reports::class, 'render'],
            default => [Admin_Dashboard::class, 'render'],
        };
    }

    public static function assets(string $hook): void
    {
        if (!str_contains($hook, 'wcqpe')) {
            return;
        }
        wp_enqueue_style('wcqpe-admin', WCQPE_URL . 'assets/admin.css', [], WCQPE_VERSION);
        wp_enqueue_script('wcqpe-admin', WCQPE_URL . 'assets/admin.js', [], WCQPE_VERSION, true);
        wp_localize_script('wcqpe-admin', 'WCQPE_ADMIN', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'searchNonce' => wp_create_nonce('wcqpe_product_search'),
            'statusNonce' => wp_create_nonce('wcqpe_operation_status'),
            'searchPlaceholder' => __('شماره، SKU یا نام محصول را وارد کنید…', 'woo-quick-price-editor'),
            'noResults' => __('محصولی پیدا نشد.', 'woo-quick-price-editor'),
            'addLabel' => __('افزودن', 'woo-quick-price-editor'),
            'jalaliToday' => __('امروز', 'woo-quick-price-editor'),
            'jalaliPrev' => __('ماه قبل', 'woo-quick-price-editor'),
            'jalaliNext' => __('ماه بعد', 'woo-quick-price-editor'),
            'jalaliMonths' => [
                __('فروردین', 'woo-quick-price-editor'),
                __('اردیبهشت', 'woo-quick-price-editor'),
                __('خرداد', 'woo-quick-price-editor'),
                __('تیر', 'woo-quick-price-editor'),
                __('مرداد', 'woo-quick-price-editor'),
                __('شهریور', 'woo-quick-price-editor'),
                __('مهر', 'woo-quick-price-editor'),
                __('آبان', 'woo-quick-price-editor'),
                __('آذر', 'woo-quick-price-editor'),
                __('دی', 'woo-quick-price-editor'),
                __('بهمن', 'woo-quick-price-editor'),
                __('اسفند', 'woo-quick-price-editor'),
            ],
            'jalaliWeekdays' => [
                __('ش', 'woo-quick-price-editor'),
                __('ی', 'woo-quick-price-editor'),
                __('د', 'woo-quick-price-editor'),
                __('س', 'woo-quick-price-editor'),
                __('چ', 'woo-quick-price-editor'),
                __('پ', 'woo-quick-price-editor'),
                __('ج', 'woo-quick-price-editor'),
            ],
        ]);
    }

    public static function requireCap(string $capability): void
    {
        if (!current_user_can($capability)) {
            wp_die(
                esc_html__('شما اجازه دسترسی به این بخش را ندارید.', 'woo-quick-price-editor'),
                esc_html__('دسترسی غیرمجاز', 'woo-quick-price-editor'),
                ['response' => 403]
            );
        }
    }

    /**
     * Enforces both dedicated capability and a valid nonce for POST handlers.
     */
    public static function guardPost(string $capability, string $action): void
    {
        self::requireCap($capability);
        check_admin_referer($action, self::NONCE);
    }

    public static function flash(string $type, string $message): void
    {
        $type = in_array($type, ['success', 'error', 'warning', 'info'], true) ? $type : 'info';
        $safe = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($message) : strip_tags($message);
        set_transient('wcqpe_notice_' . get_current_user_id(), [
            'type' => $type,
            'message' => mb_substr($safe, 0, 1000, 'UTF-8'),
        ], 120);
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function redirect(string $page, array $args = []): void
    {
        $args = array_merge(['page' => $page], $args);
        $url = add_query_arg($args, admin_url('admin.php'));
        if (defined('WCQPE_TESTING') && WCQPE_TESTING) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only control-flow signal; never rendered to clients.
            throw new \RuntimeException('WCQPE_REDIRECT:' . $url);
        }
        wp_safe_redirect($url);
        exit;
    }

    public static function renderNotices(): void
    {
        $key = 'wcqpe_notice_' . get_current_user_id();
        $notice = get_transient($key);
        if (!is_array($notice) || empty($notice['message'])) {
            return;
        }
        delete_transient($key);
        $type = in_array((string) ($notice['type'] ?? ''), ['success', 'error', 'warning', 'info'], true) ? (string) $notice['type'] : 'info';
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html((string) $notice['message']) . '</p></div>';
    }

    public static function nonceField(string $action): void
    {
        wp_nonce_field($action, self::NONCE);
    }

    /**
     * Collects product IDs from checkbox arrays and the comma/space-separated
     * quick-selection textarea. Only positive integer IDs are kept.
     *
     * @param array<string, mixed> $source
     * @return array<int, int>
     */
    public static function collectProductIds(array $source): array
    {
        $raw = [];
        $list = $source['product_ids'] ?? [];
        if (is_array($list)) {
            foreach (array_slice($list, 0, 5000) as $value) {
                if (is_scalar($value)) {
                    $raw[] = (string) wp_unslash((string) $value);
                }
            }
        }
        $text = isset($source['product_ids_raw']) && is_scalar($source['product_ids_raw'])
            ? (string) wp_unslash((string) $source['product_ids_raw'])
            : '';
        if ($text !== '') {
            $parts = preg_split('/[\s,،;]+/u', $text) ?: [];
            foreach (array_slice($parts, 0, 5000) as $part) {
                $raw[] = (string) $part;
            }
        }
        $ids = [];
        foreach ($raw as $value) {
            $value = trim($value);
            if ($value === '' || !preg_match('/^\d+$/', $value)) {
                continue;
            }
            $id = (int) $value;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        return array_map('intval', array_keys($ids));
    }

    /**
     * Collects product IDs from checkboxes/textarea and, when the
     * "select all matching filter" option is enabled, from the active
     * product-list filters.
     *
     * @param array<string, mixed> $source
     * @return array<int, int>
     */
    public static function collectSelectedIds(array $source): array
    {
        $ids = self::collectProductIds($source);
        if (empty($source['select_all_filtered'])) {
            return $ids;
        }
        $filtered = Products::idsForFilters(Products::filtersFromRequest($source), Products::MAX_SELECTION + 1);
        return array_values(array_unique(array_merge($ids, $filtered)));
    }

    /**
     * Renders a product category dropdown for the product-list filter bar.
     */
    public static function categoryDropdown(int $selected = 0, string $name = 'cat', string $id = 'wcqpe-filter-cat'): void
    {
        self::taxonomyDropdown('product_cat', __('دسته‌بندی', 'woo-quick-price-editor'), __('همه دسته‌ها', 'woo-quick-price-editor'), $selected, $name, $id);
    }

    public static function taxonomyDropdown(string $taxonomy, string $label, string $allLabel, int $selected = 0, string $name = 'term', string $id = ''): void
    {
        if (!function_exists('taxonomy_exists') || !taxonomy_exists($taxonomy)) {
            return;
        }
        $terms = [];
        if (function_exists('get_terms')) {
            $raw = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 500]);
            if (is_array($raw)) {
                $terms = $raw;
            }
        }
        $id = $id !== '' ? $id : 'wcqpe-filter-' . $name;
        echo '<label for="' . esc_attr($id) . '">' . esc_html($label) . '</label> ';
        echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '">';
        echo '<option value="0">' . esc_html($allLabel) . '</option>';
        foreach ($terms as $term) {
            if (!is_object($term) || !isset($term->term_id, $term->name)) {
                continue;
            }
            echo '<option value="' . esc_attr((string) (int) $term->term_id) . '"' . selected($selected, (int) $term->term_id, false) . '>' . esc_html((string) $term->name) . '</option>';
        }
        echo '</select> ';
    }

    /**
     * Renders one grouped dropdown with every attribute term
     * (`taxonomy:term_id` values).
     */
    public static function attributeDropdown(string $selected = '', string $name = 'attr', string $id = 'wcqpe-filter-attr'): void
    {
        if (!function_exists('wc_get_attribute_taxonomies')) {
            return;
        }
        $taxonomies = wc_get_attribute_taxonomies();
        if (!is_array($taxonomies) || $taxonomies === []) {
            return;
        }
        $groups = [];
        $budget = Products::MAX_ATTRIBUTE_TERMS;
        foreach ($taxonomies as $tax) {
            $taxonomy = function_exists('wc_attribute_taxonomy_name') ? wc_attribute_taxonomy_name((string) ($tax->attribute_name ?? '')) : '';
            if ($taxonomy === '' || !taxonomy_exists($taxonomy) || $budget <= 0) {
                continue;
            }
            $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => $budget]);
            if (!is_array($terms) || $terms === []) {
                continue;
            }
            $group = isset($tax->attribute_label) && (string) $tax->attribute_label !== '' ? (string) $tax->attribute_label : $taxonomy;
            foreach ($terms as $term) {
                if (!is_object($term) || !isset($term->term_id, $term->name)) {
                    continue;
                }
                $groups[$group][] = ['value' => $taxonomy . ':' . (int) $term->term_id, 'label' => (string) $term->name];
                $budget--;
                if ($budget <= 0) {
                    break;
                }
            }
        }
        if ($groups === []) {
            return;
        }
        echo '<label for="' . esc_attr($id) . '">' . esc_html__('ویژگی', 'woo-quick-price-editor') . '</label> ';
        echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '">';
        echo '<option value="">' . esc_html__('همه ویژگی‌ها', 'woo-quick-price-editor') . '</option>';
        foreach ($groups as $group => $options) {
            echo '<optgroup label="' . esc_attr((string) $group) . '">';
            foreach ($options as $option) {
                echo '<option value="' . esc_attr($option['value']) . '"' . selected($selected, $option['value'], false) . '>' . esc_html($option['label']) . '</option>';
            }
            echo '</optgroup>';
        }
        echo '</select> ';
    }

    /**
     * Renders the complete product filter bar (GET form) used by the quick and
     * bulk pricing pages.
     *
     * @param array{search:string, type:string, cat:int, tag:int, brand:int, attr:string, stock:string, min_price:string, max_price:string} $f
     */
    public static function renderFilterBar(array $f, string $pageSlug, string $idPrefix): void
    {
        echo '<form method="get" class="wcqpe-filter-form"><input type="hidden" name="page" value="' . esc_attr($pageSlug) . '">';
        echo '<label for="' . esc_attr($idPrefix) . '-s">' . esc_html__('جست‌وجو', 'woo-quick-price-editor') . '</label> ';
        echo '<input type="search" id="' . esc_attr($idPrefix) . '-s" name="s" value="' . esc_attr($f['search']) . '" placeholder="' . esc_attr__('نام، SKU یا شناسه محصول', 'woo-quick-price-editor') . '"> ';
        echo '<label for="' . esc_attr($idPrefix) . '-type">' . esc_html__('نوع', 'woo-quick-price-editor') . '</label> ';
        echo '<select id="' . esc_attr($idPrefix) . '-type" name="type">';
        echo '<option value="all"' . selected($f['type'], 'all', false) . '>' . esc_html__('همه', 'woo-quick-price-editor') . '</option>';
        echo '<option value="simple"' . selected($f['type'], 'simple', false) . '>' . esc_html__('ساده', 'woo-quick-price-editor') . '</option>';
        echo '<option value="variable"' . selected($f['type'], 'variable', false) . '>' . esc_html__('متغیر', 'woo-quick-price-editor') . '</option>';
        echo '</select> ';
        self::categoryDropdown($f['cat'], 'cat', $idPrefix . '-cat');
        self::taxonomyDropdown('product_tag', __('برچسب', 'woo-quick-price-editor'), __('همه برچسب‌ها', 'woo-quick-price-editor'), $f['tag'], 'tag', $idPrefix . '-tag');
        self::taxonomyDropdown('product_brand', __('برند', 'woo-quick-price-editor'), __('همه برندها', 'woo-quick-price-editor'), $f['brand'], 'brand', $idPrefix . '-brand');
        self::attributeDropdown($f['attr'], 'attr', $idPrefix . '-attr');
        echo '<label for="' . esc_attr($idPrefix) . '-stock">' . esc_html__('موجودی', 'woo-quick-price-editor') . '</label> ';
        echo '<select id="' . esc_attr($idPrefix) . '-stock" name="stock">';
        $stocks = ['' => __('همه وضعیت‌ها', 'woo-quick-price-editor'), 'instock' => __('موجود', 'woo-quick-price-editor'), 'outofstock' => __('ناموجود', 'woo-quick-price-editor'), 'onbackorder' => __('قابل سفارش (پیش‌سفارش)', 'woo-quick-price-editor')];
        foreach ($stocks as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($f['stock'], $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select> ';
        echo '<label for="' . esc_attr($idPrefix) . '-min">' . esc_html__('قیمت از', 'woo-quick-price-editor') . '</label> ';
        echo '<input type="text" inputmode="decimal" id="' . esc_attr($idPrefix) . '-min" name="min_price" value="' . esc_attr($f['min_price']) . '" class="small-text" dir="ltr"> ';
        echo '<label for="' . esc_attr($idPrefix) . '-max">' . esc_html__('تا', 'woo-quick-price-editor') . '</label> ';
        echo '<input type="text" inputmode="decimal" id="' . esc_attr($idPrefix) . '-max" name="max_price" value="' . esc_attr($f['max_price']) . '" class="small-text" dir="ltr"> ';
        submit_button(__('فیلتر', 'woo-quick-price-editor'), 'secondary', '', false);
        echo ' <a class="button-link" href="' . esc_url(admin_url('admin.php?page=' . $pageSlug)) . '">' . esc_html__('حذف فیلترها', 'woo-quick-price-editor') . '</a>';
        echo '</form>';
    }

    /**
     * @param array{search:string, type:string, cat:int, tag:int, brand:int, attr:string, stock:string, min_price:string, max_price:string} $f
     * @return array<string, string>
     */
    public static function filterQueryArgs(array $f): array
    {
        $args = [];
        if ($f['search'] !== '') {
            $args['s'] = $f['search'];
        }
        if ($f['type'] !== 'all') {
            $args['type'] = $f['type'];
        }
        foreach (['cat' => 'cat', 'tag' => 'tag', 'brand' => 'brand'] as $key => $param) {
            if ($f[$key] > 0) {
                $args[$param] = (string) $f[$key];
            }
        }
        foreach (['attr', 'stock', 'min_price', 'max_price'] as $key) {
            if ($f[$key] !== '') {
                $args[$key] = (string) $f[$key];
            }
        }
        return $args;
    }

    /**
     * Hidden filter values plus the "select all matching filter" checkbox
     * rendered inside the bulk POST form.
     *
     * @param array<string, mixed> $f
     */
    public static function filterSelectionFields(array $f): void
    {
        foreach ($f as $key => $value) {
            if (is_scalar($value)) {
                echo '<input type="hidden" name="filter_' . esc_attr((string) $key) . '" value="' . esc_attr((string) $value) . '">';
            }
        }
        echo '<p class="wcqpe-filter-all"><label><input type="checkbox" name="select_all_filtered" value="1"> ' . esc_html(sprintf(
            /* translators: %d: maximum selectable products. */
            __('همه محصولات مطابق فیلتر فعلی انتخاب شوند (حداکثر %d محصول؛ محصول متغیر به همه تنوع‌ها اعمال می‌شود)', 'woo-quick-price-editor'),
            Products::MAX_SELECTION
        )) . '</label></p>';
    }

    /**
     * Maximum allowed effective price decrease for the current user, or null
     * for unlimited/administrators.
     */
    public static function decreaseCap(): ?float
    {
        if (current_user_can(self::CAP_RESTORE)) {
            return null;
        }
        $cap = (float) get_option(Install::OPTION_MAX_PERCENT, '0');
        return $cap > 0 ? $cap : null;
    }

    public static function capMessage(float $cap): string
    {
        return sprintf(
            /* translators: %s: allowed percent value. */
            __('سقف کاهش قیمت مجاز برای نقش شما %s٪ است؛ برای این تغییر با مدیر فروشگاه هماهنگ کنید.', 'woo-quick-price-editor'),
            rtrim(rtrim(number_format($cap, 2, '.', ''), '0'), '.')
        );
    }

    /**
     * Returns an error message when the current user may not apply the
     * requested percent decrease (cap configured in settings; administrators
     * with the restore capability are never capped).
     *
     * @param array<string, mixed> $ruleInput
     */
    public static function percentCapError(array $ruleInput): ?string
    {
        $cap = self::decreaseCap();
        if ($cap === null) {
            return null;
        }
        $mode = isset($ruleInput['mode']) && is_scalar($ruleInput['mode']) ? (string) $ruleInput['mode'] : '';
        if ($mode !== 'percent_decrease') {
            return null;
        }
        $amount = isset($ruleInput['amount']) && is_scalar($ruleInput['amount']) ? (float) $ruleInput['amount'] : 0.0;
        if ($amount > $cap) {
            return self::capMessage($cap);
        }
        return null;
    }

    /**
     * Converts Latin digits to Persian digits for display.
     */
    public static function faDigits(string $text): string
    {
        return strtr($text, [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ]);
    }

    /**
     * Formats a price value with the store currency, thousand separators and
     * Persian digits for display only (stored/CSV values stay raw).
     *
     * @param mixed $raw
     */
    public static function money($raw): string
    {
        if ($raw === null || $raw === '' || !is_scalar($raw) || !is_numeric((string) $raw)) {
            return '—';
        }
        $amount = (float) $raw;
        if (function_exists('wc_price')) {
            $formatted = html_entity_decode(wp_strip_all_tags((string) wc_price($amount)), ENT_QUOTES, 'UTF-8');
            $formatted = trim(preg_replace('/\s+/u', ' ', $formatted) ?? $formatted);
        } else {
            $decimals = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
            $formatted = number_format($amount, $decimals, '.', ',');
        }
        return self::faDigits($formatted);
    }

    /**
     * Reads the shared rule inputs from a request array.
     *
     * @param array<string, mixed> $source
     * @return array{field:string, mode:string, amount:mixed, rounding:string}
     */
    public static function ruleFromRequest(array $source): array
    {
        $field = isset($source['rule_field']) && is_scalar($source['rule_field'])
            ? sanitize_key((string) wp_unslash((string) $source['rule_field']))
            : '';
        $mode = isset($source['rule_mode']) && is_scalar($source['rule_mode'])
            ? sanitize_key((string) wp_unslash((string) $source['rule_mode']))
            : '';
        $amount = isset($source['rule_amount']) && is_scalar($source['rule_amount'])
            ? trim((string) wp_unslash((string) $source['rule_amount']))
            : '';
        $rounding = isset($source['rule_rounding']) && is_scalar($source['rule_rounding'])
            ? sanitize_key((string) wp_unslash((string) $source['rule_rounding']))
            : 'none';
        return ['field' => $field, 'mode' => $mode, 'amount' => $amount, 'rounding' => $rounding];
    }

    /**
     * Reads a scalar request field safely (slashed WP input aware).
     *
     * @param array<string, mixed> $source
     */
    public static function scalarInput(array $source, string $key, string $default = ''): string
    {
        if (!isset($source[$key]) || !is_scalar($source[$key])) {
            return $default;
        }
        return (string) wp_unslash((string) $source[$key]);
    }

    public static function badge(string $label, string $tone = 'neutral'): string
    {
        $tones = ['neutral', 'success', 'warning', 'error', 'info', 'muted'];
        $tone = in_array($tone, $tones, true) ? $tone : 'neutral';
        return '<span class="wcqpe-badge wcqpe-badge-' . esc_attr($tone) . '">' . esc_html($label) . '</span>';
    }

    public static function pageHeader(string $title, string $description = ''): void
    {
        echo '<div class="wcqpe-header"><h1>' . esc_html($title) . '</h1>';
        if ($description !== '') {
            echo '<p class="wcqpe-sub">' . esc_html($description) . '</p>';
        }
        echo '</div>';
    }

    public static function statCard(string $label, string $value, string $hint = ''): void
    {
        echo '<div class="wcqpe-card"><span class="wcqpe-card-label">' . esc_html($label) . '</span><strong class="wcqpe-card-value">' . esc_html(self::faDigits($value)) . '</strong>';
        if ($hint !== '') {
            echo '<span class="wcqpe-card-hint">' . esc_html($hint) . '</span>';
        }
        echo '</div>';
    }

    public static function operationBadge(string $status): string
    {
        $tone = match ($status) {
            'completed' => 'success',
            'partial', 'needs_review' => 'warning',
            'failed' => 'error',
            'running', 'pending' => 'info',
            'canceled', 'paused' => 'muted',
            default => 'neutral',
        };
        return self::badge(Operations::statusLabel($status), $tone);
    }

    public static function itemBadge(string $status): string
    {
        $tone = match ($status) {
            'applied', 'restored' => 'success',
            'pending' => 'info',
            'skipped' => 'muted',
            'conflict', 'needs_review' => 'warning',
            'failed' => 'error',
            default => 'neutral',
        };
        $label = $status === 'needs_review'
            ? __('نیازمند بازبینی', 'woo-quick-price-editor')
            : Operations::itemStatusLabel($status);
        return self::badge($label, $tone);
    }

    public static function statusSeverityRow(string $severity): string
    {
        $tone = match ($severity) {
            'error' => 'error',
            'warning' => 'warning',
            default => 'info',
        };
        return self::badge($severity, $tone);
    }

    /**
     * Renders a compact event table for the dashboard/reports pages.
     *
     * @param array<int, object> $events
     */
    public static function renderEventTable(array $events): void
    {
        if ($events === []) {
            echo '<p class="wcqpe-muted">' . esc_html__('رخدادی ثبت نشده است.', 'woo-quick-price-editor') . '</p>';
            return;
        }
        echo '<div class="wcqpe-table-wrap"><table class="widefat striped wcqpe-table"><thead><tr>';
        echo '<th>' . esc_html__('زمان (UTC)', 'woo-quick-price-editor') . '</th><th>' . esc_html__('شدت', 'woo-quick-price-editor') . '</th><th>' . esc_html__('رخداد', 'woo-quick-price-editor') . '</th><th>' . esc_html__('پیام', 'woo-quick-price-editor') . '</th><th>' . esc_html__('مرجع', 'woo-quick-price-editor') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($events as $event) {
            $refs = [];
            if ((int) ($event->operation_id ?? 0) > 0) {
                $refs[] = __('عملیات', 'woo-quick-price-editor') . ' #' . (int) $event->operation_id;
            }
            echo '<tr>';
            echo '<td dir="ltr">' . esc_html(Schedule::formatForStore((string) $event->created_at)) . '</td>';
            echo '<td>' . wp_kses_post(self::statusSeverityRow((string) $event->severity)) . '</td>';
            echo '<td><code>' . esc_html((string) $event->event) . '</code></td>';
            echo '<td>' . esc_html((string) ($event->message ?? '')) . '</td>';
            echo '<td>' . esc_html($refs !== [] ? implode(' · ', $refs) : '—') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function renderPagination(int $paged, int $totalPages, int $total, array $args, string $pageParam = 'paged'): void
    {
        if ($totalPages <= 1) {
            return;
        }
        /* translators: %d: total number of items. */
        echo '<div class="tablenav"><div class="tablenav-pages"><span class="displaying-num">' . esc_html(self::faDigits(sprintf(__('%d مورد', 'woo-quick-price-editor'), $total))) . '</span> ';
        echo wp_kses_post((string) paginate_links([
            'base' => add_query_arg(array_merge($args, [$pageParam => '%#%']), admin_url('admin.php')),
            'format' => '',
            'current' => $paged,
            'total' => $totalPages,
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
        ]));
        echo '</div></div>';
    }

    /**
     * Renders a paginated product selector table (with checkboxes) for the bulk
     * page. Only simple and variable products are listed.
     *
     * @param array{items:array<int, array<string, mixed>>, total:int, pages:int, page:int} $result
     * @param array{search:string, type:string, cat:int, tag:int, brand:int, attr:string, stock:string, min_price:string, max_price:string} $f
     */
    public static function renderProductPicker(array $result, string $pageSlug, array $f): void
    {
        echo '<div class="wcqpe-table-wrap"><table class="widefat striped wcqpe-table"><thead><tr>';
        echo '<th class="check-column"><input type="checkbox" data-wcqpe-check-all aria-label="' . esc_attr__('انتخاب همه', 'woo-quick-price-editor') . '"></th>';
        echo '<th>' . esc_html__('محصول', 'woo-quick-price-editor') . '</th><th>' . esc_html__('نوع', 'woo-quick-price-editor') . '</th><th>' . esc_html__('قیمت عادی', 'woo-quick-price-editor') . '</th><th>' . esc_html__('قیمت فروش', 'woo-quick-price-editor') . '</th><th>' . esc_html__('تنوع‌ها', 'woo-quick-price-editor') . '</th>';
        echo '</tr></thead><tbody>';
        if ($result['items'] === []) {
            echo '<tr><td colspan="6" class="wcqpe-muted">' . esc_html__('محصولی با این فیلتر پیدا نشد.', 'woo-quick-price-editor') . '</td></tr>';
        }
        $decimals = Products::priceDecimals();
        foreach ($result['items'] as $item) {
            $id = (int) ($item['id'] ?? 0);
            $type = (string) ($item['type'] ?? '');
            $typeLabel = $type === 'variable' ? __('متغیر', 'woo-quick-price-editor') : __('ساده', 'woo-quick-price-editor');
            echo '<tr>';
            echo '<th scope="row" class="check-column"><input type="checkbox" name="product_ids[]" data-wcqpe-row-check value="' . esc_attr((string) $id) . '" aria-label="' . esc_attr(sprintf(/* translators: 1: product name, 2: product ID. */ __('انتخاب محصول %1$s (#%2$d)', 'woo-quick-price-editor'), (string) ($item['name'] ?? ''), $id)) . '"></th>';
            echo '<td><strong>' . esc_html((string) ($item['name'] ?? '')) . '</strong><br><small>#' . esc_html((string) $id) . ((string) ($item['sku'] ?? '') !== '' ? ' · ' . esc_html__('SKU:', 'woo-quick-price-editor') . ' ' . esc_html((string) $item['sku']) : '') . '</small></td>';
            echo '<td>' . esc_html($typeLabel) . ($type === 'variable' ? '<br><small>' . esc_html__('همه تنوع‌ها اعمال می‌شوند', 'woo-quick-price-editor') . '</small>' : '') . '</td>';
            echo '<td>' . esc_html(self::money(Pricing::normalizePrice((string) ($item['regular_price'] ?? ''), $decimals))) . '</td>';
            echo '<td>' . esc_html(self::money(Pricing::normalizePrice((string) ($item['sale_price'] ?? ''), $decimals))) . '</td>';
            echo '<td>' . esc_html(self::faDigits((string) (int) ($item['variations'] ?? 0))) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        $pageArgs = array_merge(['page' => $pageSlug], self::filterQueryArgs($f));
        self::renderPagination($result['page'], $result['pages'], $result['total'], $pageArgs);
    }

    /**
     * Renders the pricing rule fields.
     */
    public static function renderRuleFields(): void
    {
        echo '<div class="wcqpe-form-grid">';
        echo '<p><label for="rule_field"><strong>' . esc_html__('نوع قیمت', 'woo-quick-price-editor') . '</strong></label><br>';
        echo '<select id="rule_field" name="rule_field">';
        echo '<option value="regular_price">' . esc_html__('قیمت عادی', 'woo-quick-price-editor') . '</option>';
        echo '<option value="sale_price">' . esc_html__('قیمت فروش', 'woo-quick-price-editor') . '</option>';
        echo '</select></p>';
        echo '<p><label for="rule_mode"><strong>' . esc_html__('روش', 'woo-quick-price-editor') . '</strong></label><br>';
        echo '<select id="rule_mode" name="rule_mode">';
        foreach (Pricing::MODES as $mode) {
            echo '<option value="' . esc_attr($mode) . '">' . esc_html(Pricing::modeLabel($mode)) . '</option>';
        }
        echo '</select></p>';
        echo '<p><label for="rule_amount"><strong>' . esc_html__('مقدار (درصد یا مبلغ)', 'woo-quick-price-editor') . '</strong></label><br>';
        echo '<input id="rule_amount" name="rule_amount" type="number" min="0" step="0.0001" required class="regular-text" dir="ltr"></p>';
        echo '<p><label for="rule_rounding"><strong>' . esc_html__('رند کردن قیمت جدید', 'woo-quick-price-editor') . '</strong></label><br>';
        echo '<select id="rule_rounding" name="rule_rounding">';
        foreach (Pricing::ROUNDINGS as $rounding) {
            echo '<option value="' . esc_attr($rounding) . '">' . esc_html(Pricing::roundingLabel($rounding)) . '</option>';
        }
        echo '</select></p>';
        echo '</div>';
    }

    /**
     * Renders the AJAX product quick-search box. Selected IDs are added to the
     * shared `product_ids_raw` textarea inside the same form.
     *
     * @param array<int, int> $selectedIds
     */
    public static function renderQuickSearch(array $selectedIds): void
    {
        $idsText = implode(',', array_map('intval', $selectedIds));
        echo '<div class="wcqpe-quick-search"><label for="wcqpe-product-search"><strong>' . esc_html__('جست‌وجوی سریع محصول (نام، SKU یا شناسه)', 'woo-quick-price-editor') . '</strong></label>';
        echo '<input type="search" id="wcqpe-product-search" data-wcqpe-search placeholder="' . esc_attr__('نام، SKU یا شناسه محصول…', 'woo-quick-price-editor') . '" autocomplete="off">';
        echo '<div class="wcqpe-search-results" data-wcqpe-search-results hidden></div>';
        echo '<label for="wcqpe-selected-ids"><strong>' . esc_html__('شناسه‌های انتخابی (با ویرگول جدا شوند؛ محصول متغیر به همه تنوع‌ها اعمال می‌شود)', 'woo-quick-price-editor') . '</strong></label>';
        echo '<textarea id="wcqpe-selected-ids" name="product_ids_raw" rows="2" class="large-text" dir="ltr">' . esc_textarea($idsText) . '</textarea>';
        echo '<p class="wcqpe-muted">' . esc_html(sprintf(
            /* translators: %d: maximum selectable products. */
            __('می‌توانید از جدول محصولات نیز تیک بزنید؛ شناسه‌های هر دو روش با هم ترکیب می‌شوند (حداکثر %d محصول).', 'woo-quick-price-editor'),
            Products::MAX_SELECTION
        )) . '</p></div>';
    }
}
