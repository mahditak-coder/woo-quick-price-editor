<?php
/**
 * Uninstall entry point for Quick Price Editor for WooCommerce.
 *
 * Never loads or touches other plugins or their data.
 *
 * @package WCQPE
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$wcqpe_dir = __DIR__ . '/includes/';
foreach (['class-plugin.php', 'class-install.php', 'class-uninstall.php'] as $wcqpe_file) {
    if (is_readable($wcqpe_dir . $wcqpe_file)) {
        require_once $wcqpe_dir . $wcqpe_file;
    }
}
if (class_exists('\\WCQPE\\Uninstall')) {
    \WCQPE\Uninstall::run();
}
