<?php
declare(strict_types=1);

namespace WCQPE\Tests\Stateful;

use WCQPE\Admin;
use WCQPE\Events;
use WCQPE\History;
use WCQPE\Install;
use WCQPE\Operations;
use WCQPE\Plugin;
use WCQPE\Uninstall;

final class UninstallTest extends StatefulTestCase
{
    /** @return array<string, mixed> */
    private function seedOwnData(): array
    {
        global $wpdb;
        $admin = wp_insert_user([
            'user_login' => 'wcqpe_admin_' . strtolower(wp_generate_password(8, false)),
            'user_pass' => wp_generate_password(16),
            'user_email' => 'wcqpe-admin-' . strtolower(wp_generate_password(8, false)) . '@example.test',
            'role' => 'administrator',
        ]);
        $this->assertIsInt($admin);
        wp_set_current_user($admin);
        $productId = $this->makeProduct('محصول حذف افزونه', '100000');

        $plan = Operations::buildBulkPlan([$productId], ['field' => 'regular_price', 'mode' => 'fixed_increase', 'amount' => '1000']);
        $this->assertTrue($plan['ok']);
        $createdOp = Operations::createFromBulkPlan($plan, $admin);
        $this->assertTrue($createdOp['ok']);
        $opId = (int) $createdOp['id'];
        $historyId = History::log([
            'product_id' => $productId,
            'field' => 'regular_price',
            'old_value' => '90000.00',
            'new_value' => '100000.00',
            'actor_id' => $admin,
            'source' => 'bulk',
        ]);
        $this->assertGreaterThan(0, $historyId);
        Events::log('uninstall_probe', 'probe message', ['probe' => 1]);

        update_option('wcqpe_custom_extra', 'should-delete', false);
        set_transient('wcqpe_notice_' . $admin, ['type' => 'info', 'message' => 'x'], 120);
        update_post_meta($productId, '_wcqpe_probe', 'owned-meta');
        update_post_meta($productId, '_wctbp_probe', 'sibling-meta');
        update_post_meta($productId, '_osh_probe', 'legacy-meta');

        wp_schedule_single_event(time() + 3600, 'wcqpe_recover');
        wp_schedule_single_event(time() + 3600, 'wctbp_process_job', [99]);
        wp_schedule_single_event(time() + 3600, 'osh_process_task');
        $ownAction = as_schedule_single_action(time() + 3600, 'wcqpe_process_operation', [$opId + 500], 'wcqpe');
        $siblingAction = as_schedule_single_action(time() + 3600, 'wctbp_process_job', [123], 'wctbp');
        $this->assertIsInt($ownAction);
        $this->assertIsInt($siblingAction);

        // Foreign plugin fixtures that this plugin must never touch.
        $foreignTable = $wpdb->prefix . 'osh_campaigns';
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$foreignTable} (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, name varchar(190) NOT NULL DEFAULT '', PRIMARY KEY (id))");
        $wpdb->insert($foreignTable, ['name' => 'foreign-row'], ['%s']);
        update_option('osh_keep_me', 'foreign-value', false);
        update_option('wctbp_custom_extra', 'sibling-option', false);

        return ['admin' => $admin, 'product' => $productId, 'op' => $opId, 'own_action' => $ownAction, 'sibling_action' => $siblingAction];
    }

    private function actionExists(int $actionId): bool
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'actionscheduler_actions WHERE action_id = %d',
            $actionId
        )) > 0;
    }

    private function groupExists(string $slug): bool
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'actionscheduler_groups WHERE slug = %s',
            $slug
        )) > 0;
    }

    private function assertForeignUntouched(int $productId, int $siblingAction): void
    {
        global $wpdb;
        $foreignTable = $wpdb->prefix . 'osh_campaigns';
        $this->assertSame($foreignTable, (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($foreignTable))));
        $this->assertSame(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$foreignTable}"));
        $this->assertSame('foreign-value', (string) get_option('osh_keep_me'));
        $this->assertSame('legacy-meta', (string) get_post_meta($productId, '_osh_probe', true));
        $this->assertSame('sibling-option', (string) get_option('wctbp_custom_extra'));
        $this->assertSame('sibling-meta', (string) get_post_meta($productId, '_wctbp_probe', true));
        $this->assertTrue($this->actionExists($siblingAction));
        $this->assertTrue($this->groupExists('wctbp'));
    }

    public function testKeepModeRemovesOnlyCapabilitiesAndKeepsAllOwnData(): void
    {
        global $wpdb;
        $seeded = $this->seedOwnData();
        update_option(Install::DELETE_OPTION, 'no');
        $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_PRICING));
        $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_RESTORE));
        $this->assertTrue(get_role('shop_manager')->has_cap(Admin::CAP_PRICING));
        $this->assertFalse(get_role('shop_manager')->has_cap(Admin::CAP_RESTORE));

        Uninstall::run();

        foreach (['administrator', 'shop_manager'] as $roleName) {
            foreach (Uninstall::CAPABILITIES as $cap) {
                $this->assertFalse(get_role($roleName)->has_cap($cap), "{$roleName} still has {$cap}");
            }
        }
        foreach (Plugin::TABLES as $name) {
            $table = Plugin::table($name);
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            $this->assertSame($table, (string) $found, 'keep mode must keep own table ' . $name);
        }
        $this->assertNotNull(Operations::get($seeded['op']));
        $this->assertSame(1, (int) (History::query()['total']));
        $this->assertNotEmpty(Events::recent());
        $this->assertSame(WCQPE_DB_VERSION, (string) get_option(Install::DB_OPTION));
        $this->assertSame('should-delete', (string) get_option('wcqpe_custom_extra'));
        $this->assertSame('owned-meta', (string) get_post_meta($seeded['product'], '_wcqpe_probe', true));
        $this->assertNotFalse(wp_next_scheduled('wcqpe_recover'));
        $this->assertTrue($this->actionExists($seeded['own_action']));
        $this->assertForeignUntouched($seeded['product'], $seeded['sibling_action']);
    }

    public function testDeleteModeDropsOnlyThisProductsDataAndNeverForeignData(): void
    {
        global $wpdb;
        $seeded = $this->seedOwnData();
        update_option(Install::DELETE_OPTION, 'yes');
        $this->assertTrue($this->groupExists('wcqpe'));

        Uninstall::run();

        foreach (Plugin::TABLES as $name) {
            $table = Plugin::table($name);
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            $this->assertNull($found, 'delete mode must drop own table ' . $name);
        }
        $this->assertSame('', (string) get_option(Install::DB_OPTION));
        $this->assertSame('', (string) get_option(Install::DELETE_OPTION));
        $this->assertFalse(get_option('wcqpe_custom_extra', false));
        $this->assertFalse(get_transient('wcqpe_notice_' . $seeded['admin']));
        $this->assertSame('', (string) get_post_meta($seeded['product'], '_wcqpe_probe', true));
        foreach (['administrator', 'shop_manager'] as $roleName) {
            foreach (Uninstall::CAPABILITIES as $cap) {
                $this->assertFalse(get_role($roleName)->has_cap($cap));
            }
        }
        $this->assertFalse(wp_next_scheduled('wcqpe_recover'));
        $this->assertFalse($this->actionExists($seeded['own_action']));
        $this->assertFalse($this->groupExists('wcqpe'));
        $this->assertForeignUntouched($seeded['product'], $seeded['sibling_action']);
    }

    public function testActivationSeedsSafeDefaultsAndCapabilities(): void
    {
        $this->assertSame('no', (string) get_option(Install::DELETE_OPTION));
        $this->assertSame(WCQPE_DB_VERSION, (string) get_option(Install::DB_OPTION));
        $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_PRICING));
        $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_RESTORE));
        $this->assertTrue(get_role('shop_manager')->has_cap(Admin::CAP_PRICING));
        $this->assertFalse(get_role('shop_manager')->has_cap(Admin::CAP_RESTORE));
        $this->assertTrue(Plugin::asAvailable());
        $this->assertTrue(as_has_scheduled_action('wcqpe_recover', [], 'wcqpe'));
        $this->assertTrue(as_has_scheduled_action('wcqpe_cleanup', [], 'wcqpe'));
        $this->assertFalse(as_has_scheduled_action('wcqpe_campaign_catchup', [], 'wcqpe'));
    }
}
