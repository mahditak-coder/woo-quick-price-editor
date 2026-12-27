<?php
/**
 * Price editor dashboard: counters, recent activity, quick links and limited
 * settings (data policy, percent-decrease cap, retention).
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Dashboard
{
    public static function registerHooks(): void
    {
        add_action('admin_post_wcqpe_save_settings', [self::class, 'handleSaveSettings']);
    }

    public static function handleSaveSettings(): void
    {
        Admin::guardPost(Admin::CAP_RESTORE, 'wcqpe_save_settings');
        $delete = !empty($_POST['delete_data_on_uninstall']) ? 'yes' : 'no';
        if ($delete === 'yes' && empty($_POST['confirm_delete'])) {
            Admin::flash('error', __('برای فعال‌کردن حذف داده در Uninstall باید کادر تأیید صریح را علامت بزنید.', 'woo-quick-price-editor'));
            Admin::redirect('wcqpe');
        }
        $previous = (string) get_option(Install::DELETE_OPTION, 'no');
        update_option(Install::DELETE_OPTION, $delete, false);
        $maxPercentRaw = trim(Admin::scalarInput($_POST, 'max_percent_decrease', '0'));
        $maxPercent = is_numeric($maxPercentRaw) ? (float) $maxPercentRaw : 0.0;
        $maxPercent = max(0.0, min(100.0, $maxPercent));
        $maxPercentStored = rtrim(rtrim(number_format($maxPercent, 2, '.', ''), '0'), '.');
        if ($maxPercentStored === '') {
            $maxPercentStored = '0';
        }
        update_option(Install::OPTION_MAX_PERCENT, $maxPercentStored, false);
        $retentionRaw = trim(Admin::scalarInput($_POST, 'retention_days', '0'));
        $retention = is_numeric($retentionRaw) ? (int) $retentionRaw : 0;
        $retention = max(0, min(3650, $retention));
        update_option(Install::OPTION_RETENTION_DAYS, (string) $retention, false);
        Events::log('settings_saved', $delete === 'yes'
            ? __('گزینه حذف داده این افزونه در Uninstall فعال شد.', 'woo-quick-price-editor')
            : __('گزینه حذف داده این افزونه در Uninstall غیرفعال شد (حفظ داده پیش‌فرض).', 'woo-quick-price-editor'), [
                'previous' => $previous,
                'current' => $delete,
                'max_percent_decrease' => $maxPercentStored,
                'retention_days' => $retention,
            ]);
        Admin::flash('success', $delete === 'yes'
            ? __('تنظیمات ذخیره شد: در Uninstall فقط داده‌های همین افزونه (wcqpe_*) حذف می‌شوند.', 'woo-quick-price-editor')
            : __('تنظیمات ذخیره شد: داده‌های این افزونه در Uninstall حفظ می‌شوند (پیش‌فرض امن).', 'woo-quick-price-editor'));
        Admin::redirect('wcqpe');
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PRICING);
        $operationCounts = Operations::dashboardCounts();
        $historyCount = self::historyCount();
        $recentOperations = Operations::query([], 1, 8);

        echo '<div class="wrap wcqpe-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('داشبورد ویرایشگر قیمت', 'woo-quick-price-editor'),
            __('قیمت محصولات را سریع، گروهی و ایمن تغییر دهید: ویرایش تک‌محصولی و لیستی، تغییر گروهی با درصد یا مبلغ و رند کردن، ورود CSV، تاریخچه کامل و بازگردانی بدون آسیب به تغییرات جدیدتر.', 'woo-quick-price-editor')
        );
        if (!Plugin::asAvailable()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('زمان‌بند Action Scheduler در دسترس نیست؛ پیش‌نمایش‌ها کار می‌کنند اما عملیات گروهی ایجاد نمی‌شود.', 'woo-quick-price-editor') . '</p></div>';
        }
        echo '<div class="wcqpe-cards">';
        Admin::statCard(__('کل عملیات', 'woo-quick-price-editor'), (string) $operationCounts['total']);
        Admin::statCard(__('در انتظار / در حال اجرا', 'woo-quick-price-editor'), (string) $operationCounts['active']);
        Admin::statCard(__('ناموفق / نسبی / نیازمند بازبینی', 'woo-quick-price-editor'), (string) $operationCounts['failed']);
        Admin::statCard(__('اقلام متعارض', 'woo-quick-price-editor'), (string) $operationCounts['conflicts']);
        Admin::statCard(__('ردیف‌های تاریخچه قیمت', 'woo-quick-price-editor'), (string) $historyCount);
        echo '</div>';

        echo '<section class="wcqpe-panel"><h2>' . esc_html__('شروع سریع', 'woo-quick-price-editor') . '</h2><p class="wcqpe-quick-links">';
        echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=wcqpe-quick')) . '">' . esc_html__('ویرایش سریع قیمت', 'woo-quick-price-editor') . '</a> ';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=wcqpe-bulk')) . '">' . esc_html__('قیمت‌گذاری گروهی', 'woo-quick-price-editor') . '</a> ';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=wcqpe-import')) . '">' . esc_html__('ورود و خروج CSV', 'woo-quick-price-editor') . '</a> ';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=wcqpe-history')) . '">' . esc_html__('تاریخچه قیمت', 'woo-quick-price-editor') . '</a> ';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=wcqpe-reports')) . '">' . esc_html__('گزارش عملیات', 'woo-quick-price-editor') . '</a>';
        echo '</p><p class="wcqpe-muted">' . esc_html__('همه تغییرات قیمت تاریخچه می‌گیرند و بازگردانی همیشه با پیش‌نمایش و بررسی قیمت فعلی انجام می‌شود.', 'woo-quick-price-editor') . '</p></section>';

        echo '<section class="wcqpe-panel"><h2>' . esc_html__('عملیات‌های اخیر', 'woo-quick-price-editor') . '</h2>';
        $items = $recentOperations['items'] ?? [];
        if ($items === []) {
            echo '<p class="wcqpe-muted">' . esc_html__('هنوز عملیاتی ثبت نشده است.', 'woo-quick-price-editor') . '</p>';
        } else {
            echo '<div class="wcqpe-table-wrap"><table class="widefat striped wcqpe-table"><thead><tr>';
            echo '<th>#</th><th>' . esc_html__('نوع', 'woo-quick-price-editor') . '</th><th>' . esc_html__('وضعیت', 'woo-quick-price-editor') . '</th><th>' . esc_html__('پیشرفت', 'woo-quick-price-editor') . '</th><th>' . esc_html__('ایجاد (UTC)', 'woo-quick-price-editor') . '</th><th></th>';
            echo '</tr></thead><tbody>';
            foreach ($items as $operation) {
                $id = (int) $operation->id;
                echo '<tr>';
                echo '<td>' . esc_html((string) $id) . '</td>';
                echo '<td>' . esc_html(Operations::typeLabel((string) $operation->type)) . '</td>';
                echo '<td>' . wp_kses_post(Admin::operationBadge((string) $operation->status)) . '</td>';
                echo '<td dir="ltr">' . esc_html((string) (int) $operation->processed . ' / ' . (string) (int) $operation->total) . '</td>';
                echo '<td dir="ltr">' . esc_html((string) $operation->created_at) . '</td>';
                echo '<td><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=wcqpe-reports&operation_id=' . $id)) . '">' . esc_html__('جزئیات', 'woo-quick-price-editor') . '</a></td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section>';

        echo '<section class="wcqpe-panel"><h2>' . esc_html__('رخدادهای اخیر', 'woo-quick-price-editor') . '</h2>';
        Admin::renderEventTable(Events::recent(15));
        echo '</section>';

        if (current_user_can(Admin::CAP_RESTORE)) {
            self::renderSettings();
        }
        echo '</div>';
    }

    private static function historyCount(): int
    {
        global $wpdb;
        return (int) ($wpdb->get_var('SELECT COUNT(*) FROM ' . Plugin::table('price_history')) ?: 0);
    }

    private static function renderSettings(): void
    {
        $delete = (string) get_option(Install::DELETE_OPTION, 'no');
        $maxPercent = (string) get_option(Install::OPTION_MAX_PERCENT, '0');
        $retention = (string) get_option(Install::OPTION_RETENTION_DAYS, '0');
        echo '<section class="wcqpe-panel" id="wcqpe-settings"><h2>' . esc_html__('تنظیمات (فقط مدیر)', 'woo-quick-price-editor') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcqpe-form">';
        echo '<input type="hidden" name="action" value="wcqpe_save_settings">';
        Admin::nonceField('wcqpe_save_settings');
        echo '<p><label><input type="checkbox" name="delete_data_on_uninstall" value="1"' . checked($delete, 'yes', false) . '> ' . esc_html__('در صورت حذف افزونه (Uninstall)، جدول‌ها و تنظیمات همین افزونه (wcqpe_*) پاک شوند (پیش‌فرض: حفظ داده).', 'woo-quick-price-editor') . '</label></p>';
        echo '<p><label class="wcqpe-confirm-line"><input type="checkbox" name="confirm_delete" value="1"> ' . esc_html__('تأیید می‌کنم با فعال‌کردن این گزینه، داده‌های افزونه در Uninstall حذف می‌شود.', 'woo-quick-price-editor') . '</label></p>';
        echo '<p><label for="wcqpe-max-percent"><strong>' . esc_html__('سقف درصد کاهش قیمت برای نقش‌های غیرمدیر (روی نتیجه نهایی همه روش‌ها؛ ۰ = بدون سقف)', 'woo-quick-price-editor') . '</strong></label><br>';
        echo '<input id="wcqpe-max-percent" name="max_percent_decrease" type="number" min="0" max="100" step="0.01" value="' . esc_attr($maxPercent) . '" class="small-text" dir="ltr"></p>';
        echo '<p><label for="wcqpe-retention"><strong>' . esc_html__('مدت نگه‌داری رخدادها و عملیات پایان‌یافته (روز؛ ۰ = همیشه)', 'woo-quick-price-editor') . '</strong></label><br>';
        echo '<input id="wcqpe-retention" name="retention_days" type="number" min="0" max="3650" step="1" value="' . esc_attr($retention) . '" class="small-text" dir="ltr"></p>';
        echo '<p class="wcqpe-muted">' . esc_html__('پاک‌سازی خودکار هرگز تاریخچه قیمت را حذف نمی‌کند.', 'woo-quick-price-editor') . '</p>';
        echo '<p><button class="button button-primary" type="submit">' . esc_html__('ذخیره تنظیمات', 'woo-quick-price-editor') . '</button></p>';
        echo '</form></section>';
    }
}
