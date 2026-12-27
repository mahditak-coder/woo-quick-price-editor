<?php
/**
 * Plugin Name:       Quick Price Editor for WooCommerce
 * Plugin URI:        https://github.com/mahditak-coder/woo-quick-price-editor
 * Description:       ویرایش سریع و گروهی قیمت محصولات ووکامرس با فیلترهای کامل، رند کردن قیمت، ورود و خروج CSV، پیش‌نمایش امن، تاریخچه کامل و بازگردانی بدون آسیب به تغییرات جدید.
 * Version:           1.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.5
 * WC tested up to:   11.4
 * Author:            Mahdi Tak
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       woo-quick-price-editor
 * Domain Path:       /languages
 *
 * @package WCQPE
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WCQPE_VERSION', '1.1.0');
define('WCQPE_DB_VERSION', '1.1.0');
define('WCQPE_FILE', __FILE__);
define('WCQPE_DIR', plugin_dir_path(__FILE__));
define('WCQPE_URL', plugin_dir_url(__FILE__));
define('WCQPE_BASENAME', plugin_basename(__FILE__));
define('WCQPE_TEXT_DOMAIN', 'woo-quick-price-editor');
define('WCQPE_AS_GROUP', 'wcqpe');

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'WCQPE\\', 6) !== 0) {
        return;
    }
    $name = substr($class, 6);
    $file = WCQPE_DIR . 'includes/class-' . strtolower(str_replace('_', '-', $name)) . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, ['WCQPE\\Install', 'activate']);
register_deactivation_hook(__FILE__, ['WCQPE\\Install', 'deactivate']);

add_action('before_woocommerce_init', static function (): void {
    if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', static function (): void {
    \WCQPE\Plugin::boot();
}, 20);

add_action('init', static function (): void {
    load_plugin_textdomain(WCQPE_TEXT_DOMAIN, false, dirname(WCQPE_BASENAME) . '/languages');
}, 1);
