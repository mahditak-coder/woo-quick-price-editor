<?php
/**
 * Product hook registration.
 *
 * Only this product's dedicated Action Scheduler hooks (group `wcqpe`) are
 * registered. No other plugin hooks or messaging hooks are touched.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Hooks
{
    public static function register(): void
    {
        add_action('wcqpe_process_operation', [Operations::class, 'handleAction'], 10, 1);
        add_action('wcqpe_recover', [Operations::class, 'recover'], 10, 0);
        add_action('wcqpe_cleanup', [Operations::class, 'cleanup'], 10, 0);
    }
}
