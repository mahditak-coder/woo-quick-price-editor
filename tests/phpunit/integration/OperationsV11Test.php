<?php
declare(strict_types=1);

namespace WCQPE\Tests\Integration;

use WCQPE\Admin;
use WCQPE\Admin_Bulk;
use WCQPE\Admin_History;
use WCQPE\Admin_Reports;
use WCQPE\History;
use WCQPE\Install;
use WCQPE\Jalali;
use WCQPE\Operations;
use WCQPE\Plugin;
use WCQPE\Products;

/**
 * Covers version 1.1 features: category/filter selection, Jalali inputs,
 * percent cap for non-admin roles, one-click operation restore and retention
 * cleanup.
 */
final class OperationsV11Test extends IntegrationTestCase
{
    public function testFilterSelectionByCategoryAndSelectAllMergesIds(): void
    {
        $inCategory = $this->makeProduct(['name' => 'کتگوری الف', 'regular_price' => '100000']);
        $other = $this->makeProduct(['name' => 'کتگوری ب', 'regular_price' => '200000']);
        $term = wp_insert_term('دسته ویژه تست', 'product_cat');
        $this->assertIsArray($term);
        $termId = (int) $term['term_id'];
        wp_set_object_terms($inCategory, [$termId], 'product_cat');
        wp_set_object_terms($other, [$termId], 'product_cat');

        $ids = Products::idsForFilters(['cat' => $termId], 10);
        $this->assertContains($inCategory, $ids);
        $this->assertContains($other, $ids);

        $simpleOnly = Products::idsForFilters(['cat' => $termId, 'type' => 'simple'], 10);
        $this->assertContains($inCategory, $simpleOnly);

        $emptyCategoryIds = Products::idsForFilters(['cat' => 999999], 10);
        $this->assertSame([], $emptyCategoryIds);

        $merged = Admin::collectSelectedIds([
            'product_ids' => ['123456'],
            'filter_cat' => (string) $termId,
            'filter_type' => 'all',
            'filter_s' => '',
            'select_all_filtered' => '1',
        ]);
        $this->assertContains(123456, $merged);
        $this->assertContains($inCategory, $merged);

        $withoutFilter = Admin::collectSelectedIds([
            'product_ids' => ['123456'],
            'filter_cat' => (string) $termId,
        ]);
        $this->assertSame([123456], $withoutFilter);

        // The selected IDs flow into a normal bulk plan.
        $plan = Operations::buildBulkPlan($ids, ['field' => 'regular_price', 'mode' => 'fixed_increase', 'amount' => '1000']);
        $this->assertTrue($plan['ok']);
        $this->assertCount(2, $plan['items']);
    }

    public function testPercentDecreaseCapAppliesToShopManagerOnly(): void
    {
        update_option(Install::OPTION_MAX_PERCENT, '10');
        $product = $this->makeProduct(['regular_price' => '100000']);

        $manager = $this->makeShopManager();
        $previewNonce = wp_create_nonce('wcqpe_preview_bulk');
        $_POST = [
            '_wcqpe_nonce' => $previewNonce,
            'product_ids' => [(string) $product],
            'rule_field' => 'regular_price',
            'rule_mode' => 'percent_decrease',
            'rule_amount' => '25',
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Bulk::handlePreview();
        });
        $this->assertSame('wcqpe-bulk', $this->redirectQuery($url)['page'] ?? '');
        $notice = get_transient('wcqpe_notice_' . $manager);
        $this->assertIsArray($notice);
        $this->assertSame('error', $notice['type']);
        $this->assertFalse(get_transient(Admin_Bulk::TRANSIENT_PREFIX . $manager));

        // Within the cap the manager is allowed.
        $_POST['rule_amount'] = '8';
        $this->captureRedirect(static function (): void {
            Admin_Bulk::handlePreview();
        });
        $this->assertIsArray(get_transient(Admin_Bulk::TRANSIENT_PREFIX . $manager));

        // Administrators (restore capability) are never capped.
        $admin = $this->makeAdminUser();
        $_POST = [
            '_wcqpe_nonce' => wp_create_nonce('wcqpe_preview_bulk'),
            'product_ids' => [(string) $product],
            'rule_field' => 'regular_price',
            'rule_mode' => 'percent_decrease',
            'rule_amount' => '25',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Bulk::handlePreview();
        });
        $this->assertIsArray(get_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin));
        update_option(Install::OPTION_MAX_PERCENT, '0');
    }

    public function testOneClickRestoreOfFinishedOperationBuildsPreviewAndRestoresPrice(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $plan = Operations::buildBulkPlan([$product], ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '10']);
        $created = Operations::createFromBulkPlan($plan, $admin);
        $this->assertTrue($created['ok']);
        $opId = (int) $created['id'];
        $result = Operations::processChunk($opId, 'bulk-worker', 10);
        $this->assertSame('completed', $result['status']);
        $this->assertSame('110000.00', $this->price($product)['regular_price']);

        $_POST = [
            '_wcqpe_nonce' => wp_create_nonce('wcqpe_restore_operation'),
            'operation_id' => (string) $opId,
            'confirm_restore_op' => '1',
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Reports::handleRestoreOperation();
        });
        $query = $this->redirectQuery($url);
        $this->assertSame('wcqpe-history', $query['page'] ?? '');
        $this->assertSame('1', $query['restore'] ?? '');
        $stored = get_transient(Admin_History::RESTORE_PREFIX . $admin);
        $this->assertIsArray($stored);
        $this->assertNotEmpty($stored['token']);
        $this->assertSame('pending', $stored['plan']['items'][0]['item_status']);
        $this->assertSame('110000.00', $this->price($product)['regular_price'], 'preview must not change prices');

        $_POST = [
            '_wcqpe_nonce' => wp_create_nonce('wcqpe_restore_apply'),
            'preview_token' => (string) $stored['token'],
        ];
        $applyUrl = $this->captureRedirect(static function (): void {
            Admin_History::handleRestoreApply();
        });
        $applyQuery = $this->redirectQuery($applyUrl);
        $this->assertSame('wcqpe-reports', $applyQuery['page'] ?? '');
        $restoreOpId = (int) ($applyQuery['operation_id'] ?? 0);
        $this->assertGreaterThan(0, $restoreOpId);
        $restored = Operations::processChunk($restoreOpId, 'restore-worker', 10);
        $this->assertSame('completed', $restored['status']);
        $this->assertSame('100000.00', $this->price($product)['regular_price']);
        $history = History::query(['operation_id' => $restoreOpId], 1, 10);
        $this->assertSame(1, $history['total']);
        $this->assertSame('restore', $history['items'][0]->source);
    }

    public function testRetentionCleanupRemovesOldEventsAndFinishedOperationsButKeepsHistory(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        update_option(Install::OPTION_RETENTION_DAYS, '30');

        $old = gmdate('Y-m-d H:i:s', time() - (40 * 86400));
        $wpdb->insert(Plugin::table('events'), [
            'severity' => 'info',
            'event' => 'old_event',
            'message' => 'قدیمی',
            'context_json' => null,
            'created_at' => $old,
        ], ['%s', '%s', '%s', '%s', '%s']);
        $wpdb->insert(Plugin::table('events'), [
            'severity' => 'info',
            'event' => 'fresh_event',
            'message' => 'تازه',
            'context_json' => null,
            'created_at' => Plugin::nowUtc(),
        ], ['%s', '%s', '%s', '%s', '%s']);

        $operationId = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . Plugin::table('operations') . " WHERE status = 'completed' AND finished_at < %s LIMIT 1",
            $old
        ));
        $this->assertSame(0, $operationId);
        $wpdb->insert(Plugin::table('operations'), [
            'type' => 'bulk_price',
            'status' => 'completed',
            'params_json' => '{}',
            'cursor' => 0,
            'total' => 1,
            'processed' => 1,
            'failed' => 0,
            'created_by' => $admin,
            'created_at' => $old,
            'updated_at' => $old,
            'finished_at' => $old,
        ], ['%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s']);
        $oldOpId = (int) $wpdb->insert_id;
        $wpdb->insert(Plugin::table('operation_items'), [
            'operation_id' => $oldOpId,
            'product_id' => $product,
            'variation_id' => 0,
            'field' => 'regular_price',
            'item_status' => 'applied',
        ], ['%d', '%d', '%d', '%s', '%s']);
        $historyId = History::log([
            'operation_id' => $oldOpId,
            'product_id' => $product,
            'field' => 'regular_price',
            'old_value' => '90000',
            'new_value' => '100000',
            'changed_at' => $old,
            'actor_id' => $admin,
            'source' => 'bulk',
        ]);
        $this->assertGreaterThan(0, $historyId);

        Operations::cleanup();

        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('events') . ' WHERE event = %s',
            'old_event'
        )));
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('events') . ' WHERE event = %s',
            'fresh_event'
        )));
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('operations') . ' WHERE id = %d',
            $oldOpId
        )));
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('operation_items') . ' WHERE operation_id = %d',
            $oldOpId
        )));
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('price_history') . ' WHERE id = %d',
            $historyId
        )), 'price history must never be deleted automatically');
        update_option(Install::OPTION_RETENTION_DAYS, '0');
    }
}
