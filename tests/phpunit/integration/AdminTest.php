<?php
declare(strict_types=1);

namespace WCQPE\Tests\Integration;

use WCQPE\Admin;
use WCQPE\Admin_Bulk;
use WCQPE\Admin_Dashboard;
use WCQPE\Admin_History;
use WCQPE\Admin_Import;
use WCQPE\Admin_Quick;
use WCQPE\Admin_Reports;
use WCQPE\History;
use WCQPE\Operations;
use WCQPE\Quick_Edit;

final class AdminTest extends IntegrationTestCase
{
    /** @return array<int, array{0:string, 1:array{0:class-string, 1:string}, 2:string}> */
    private function guardedPostHandlers(): array
    {
        return [
            ['wcqpe_preview_bulk', [Admin_Bulk::class, 'handlePreview'], Admin::CAP_PRICING],
            ['wcqpe_apply_bulk', [Admin_Bulk::class, 'handleApply'], Admin::CAP_PRICING],
            ['wcqpe_quick_save', [Admin_Quick::class, 'handleSave'], Admin::CAP_PRICING],
            ['wcqpe_import_preview', [Admin_Import::class, 'handlePreview'], Admin::CAP_PRICING],
            ['wcqpe_import_apply', [Admin_Import::class, 'handleApply'], Admin::CAP_PRICING],
            ['wcqpe_import_template', [Admin_Import::class, 'handleTemplate'], Admin::CAP_PRICING],
            ['wcqpe_import_export_current', [Admin_Import::class, 'handleExportCurrent'], Admin::CAP_PRICING],
            ['wcqpe_restore_preview', [Admin_History::class, 'handleRestorePreview'], Admin::CAP_RESTORE],
            ['wcqpe_restore_apply', [Admin_History::class, 'handleRestoreApply'], Admin::CAP_RESTORE],
            ['wcqpe_export_history', [Admin_History::class, 'handleExport'], Admin::CAP_PRICING],
            ['wcqpe_export_operations', [Admin_Reports::class, 'handleExport'], Admin::CAP_PRICING],
            ['wcqpe_restore_operation', [Admin_Reports::class, 'handleRestoreOperation'], Admin::CAP_RESTORE],
            ['wcqpe_save_settings', [Admin_Dashboard::class, 'handleSaveSettings'], Admin::CAP_RESTORE],
        ];
    }

    public function testAdminHooksCapabilitiesAndPostGuardRejectAnonymousAndMissingNonce(): void
    {
        $adminRole = get_role('administrator');
        $managerRole = get_role('shop_manager');
        $this->assertTrue($adminRole->has_cap(Admin::CAP_PRICING));
        $this->assertTrue($adminRole->has_cap(Admin::CAP_RESTORE));
        $this->assertTrue($managerRole->has_cap(Admin::CAP_PRICING));
        $this->assertFalse($managerRole->has_cap(Admin::CAP_RESTORE));
        $this->assertFalse($adminRole->has_cap('wcqpe_manage_campaigns'));

        Admin::register();
        $handlers = $this->guardedPostHandlers();
        foreach ($handlers as [$action, $callback]) {
            $this->assertNotFalse(has_action('admin_post_' . $action, $callback), 'missing admin_post hook for ' . $action);
        }
        $this->assertNotFalse(has_action('wp_ajax_wcqpe_product_search', [Admin_Bulk::class, 'ajaxProductSearch']));
        $this->assertNotFalse(has_action('wp_ajax_wcqpe_operation_status', [Admin_Reports::class, 'ajaxOperationStatus']));

        wp_set_current_user(0);
        foreach ($handlers as [$action, $callback]) {
            $_POST = ['_wcqpe_nonce' => wp_create_nonce($action)];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
        }

        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        foreach ($handlers as [$action, $callback]) {
            $_POST = ['_wcqpe_nonce' => wp_create_nonce($action)];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
        }

        $manager = $this->makeShopManager();
        foreach ($handlers as [$action, $callback, $cap]) {
            if ($cap === Admin::CAP_RESTORE) {
                $_POST = ['_wcqpe_nonce' => wp_create_nonce($action)];
                $this->expectWpDie(static function () use ($callback): void {
                    call_user_func($callback);
                }, 403);
            }
        }
        $_POST = ['_wcqpe_nonce' => wp_create_nonce('wcqpe_preview_bulk')];
        $this->syncRequest();
        Admin::guardPost(Admin::CAP_PRICING, 'wcqpe_preview_bulk');
        $this->assertSame($manager, get_current_user_id());

        $admin = $this->makeAdminUser();
        foreach ($handlers as [$action, $callback]) {
            $_POST = [];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
            $_POST = ['_wcqpe_nonce' => wp_create_nonce('wrong_action')];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
        }
        $_POST = ['_wcqpe_nonce' => wp_create_nonce('wcqpe_save_settings')];
        $this->syncRequest();
        Admin::guardPost(Admin::CAP_RESTORE, 'wcqpe_save_settings');
        $this->assertSame($admin, get_current_user_id());

        wp_set_current_user($subscriber);
        $this->expectWpDie(static function (): void {
            Admin::requireCap(Admin::CAP_PRICING);
        }, 403);
    }

    public function testMenuRegistersSixPagesWithDedicatedCapabilitiesAndAssetsLocalizeNonces(): void
    {
        $admin = $this->makeAdminUser();
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        global $menu, $submenu, $_registered_pages;
        $menu = [];
        $submenu = [];
        $_registered_pages = [];
        Admin::menu();
        $slugs = [];
        foreach ((array) $menu as $item) {
            if (isset($item[2]) && str_starts_with((string) $item[2], 'wcqpe')) {
                $slugs[(string) $item[2]] = [(string) $item[0], (string) $item[1]];
            }
        }
        $this->assertArrayHasKey('wcqpe', $slugs);
        $this->assertSame(Admin::CAP_PRICING, $slugs['wcqpe'][1]);
        $subSlugs = [];
        foreach ((array) ($submenu['wcqpe'] ?? []) as $item) {
            $subSlugs[(string) $item[2]] = [(string) $item[0], (string) $item[1]];
        }
        foreach (['wcqpe-quick', 'wcqpe-bulk', 'wcqpe-import', 'wcqpe-history', 'wcqpe-reports'] as $slug) {
            $this->assertArrayHasKey($slug, $subSlugs);
            $this->assertSame(Admin::CAP_PRICING, $subSlugs[$slug][1]);
        }
        $this->assertArrayNotHasKey('wcqpe-campaigns', $subSlugs);
        $this->assertCount(6, $subSlugs);

        wp_set_current_user($admin);
        Admin::assets('toplevel_page_wcqpe');
        $this->assertTrue(wp_style_is('wcqpe-admin', 'enqueued'));
        $this->assertTrue(wp_script_is('wcqpe-admin', 'enqueued'));
        $data = (string) wp_scripts()->get_data('wcqpe-admin', 'data');
        $this->assertStringContainsString('WCQPE_ADMIN', $data);
        $this->assertStringContainsString('searchNonce', $data);
        $this->assertStringContainsString('statusNonce', $data);
        $this->assertStringContainsString('jalaliMonths', $data);
        $this->assertStringNotContainsString('secret', $data);
    }

    public function testAjaxProductSearchRequiresNonceAndCapabilityAndReturnsMinimalFields(): void
    {
        $product = $this->makeProduct(['name' => 'کالای جست‌وجوی ادمین', 'regular_price' => '33000', 'sku' => 'SKU-ADM-1']);
        Admin::register();

        wp_set_current_user(0);
        $_REQUEST = ['term' => 'SKU-ADM-1'];
        $this->expectWpDie(function (): void {
            $this->withAjax(static function (): void {
                Admin_Bulk::ajaxProductSearch();
            });
        }, 403);

        $this->makeAdminUser();
        $_REQUEST = ['nonce' => wp_create_nonce('wcqpe_product_search'), 'term' => 'SKU-ADM-1'];
        $response = $this->runAjax(static function (): void {
            Admin_Bulk::ajaxProductSearch();
        });
        $this->assertTrue($response['success'] ?? false);
        $found = null;
        foreach (($response['data']['items'] ?? []) as $item) {
            if ((int) $item['id'] === $product) {
                $found = $item;
            }
        }
        $this->assertNotNull($found);
        $this->assertSame('simple', $found['type']);
        $keys = array_keys($found);
        sort($keys);
        $this->assertSame(['id', 'price', 'regular_price', 'sale_price', 'title', 'type'], $keys);

        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        $_REQUEST = ['nonce' => wp_create_nonce('wcqpe_product_search'), 'term' => 'SKU-ADM-1'];
        $denied = $this->runAjax(static function (): void {
            Admin_Bulk::ajaxProductSearch();
        });
        $this->assertFalse($denied['success'] ?? true);
    }

    public function testBulkAdminFlowRequiresPreviewTokenAndCreatesBackgroundOperation(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $previewNonce = wp_create_nonce('wcqpe_preview_bulk');
        $_POST = [
            '_wcqpe_nonce' => $previewNonce,
            'product_ids' => [(string) $product, 'not-a-number', '0'],
            'rule_field' => 'regular_price',
            'rule_mode' => 'percent_increase',
            'rule_amount' => '10',
            'rule_rounding' => 'nearest_1000',
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Bulk::handlePreview();
        });
        $query = $this->redirectQuery($url);
        $this->assertSame('wcqpe-bulk', $query['page'] ?? '');
        $this->assertSame('1', $query['preview'] ?? '');
        $stored = get_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin);
        $this->assertIsArray($stored);
        $this->assertSame('110000.00', $stored['plan']['items'][0]['after']['regular_price']);
        $this->assertSame('100000', $this->price($product)['regular_price'], 'preview must not change price');
        $this->assertSame(0, (int) (Operations::query()['total']));

        $applyNonce = wp_create_nonce('wcqpe_apply_bulk');
        $_POST = ['_wcqpe_nonce' => $applyNonce, 'preview_token' => 'wrong-token'];
        $wrong = $this->captureRedirect(static function (): void {
            Admin_Bulk::handleApply();
        });
        $this->assertSame('wcqpe-bulk', $this->redirectQuery($wrong)['page'] ?? '');

        $_POST = ['_wcqpe_nonce' => $applyNonce, 'preview_token' => $stored['token']];
        $applied = $this->captureRedirect(static function (): void {
            Admin_Bulk::handleApply();
        });
        $opId = (int) ($this->redirectQuery($applied)['operation_id'] ?? 0);
        $this->assertGreaterThan(0, $opId);
        $this->assertSame('pending', Operations::get($opId)->status);
        $this->assertTrue(as_has_scheduled_action('wcqpe_process_operation', [$opId], 'wcqpe'));
        $this->assertSame('100000', $this->price($product)['regular_price'], 'apply must queue, not process inline');

        $expired = get_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin);
        $this->assertFalse($expired);
    }

    public function testQuickEditFlowSavesChangedFieldsRecordsHistoryAndDetectsStaleConflict(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000', 'sale_price' => '90000']);

        $_POST = [
            '_wcqpe_nonce' => wp_create_nonce('wcqpe_quick_save'),
            'rows' => [
                [
                    'product_id' => (string) $product,
                    'variation_id' => '0',
                    'regular_price' => '120000',
                    'sale_price' => '110000',
                    'original_regular' => '100000',
                    'original_sale' => '90000',
                ],
            ],
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Quick::handleSave();
        });
        $this->assertSame('wcqpe-quick', $this->redirectQuery($url)['page'] ?? '');
        $this->assertSame('120000.00', $this->price($product)['regular_price']);
        $this->assertSame('110000.00', $this->price($product)['sale_price']);
        $history = History::query(['product_id' => $product], 1, 10);
        $this->assertSame(2, $history['total']);
        $this->assertSame('quick', $history['items'][0]->source);
        $this->assertSame($admin, (int) $history['items'][0]->actor_id);

        // Invalid sale price (not below regular) is rejected with an error notice.
        $_POST = [
            '_wcqpe_nonce' => wp_create_nonce('wcqpe_quick_save'),
            'rows' => [
                [
                    'product_id' => (string) $product,
                    'variation_id' => '0',
                    'regular_price' => '50000',
                    'sale_price' => '60000',
                    'original_regular' => '120000',
                    'original_sale' => '110000',
                ],
            ],
        ];
        $this->captureRedirect(static function (): void {
            Admin_Quick::handleSave();
        });
        $this->assertSame('120000.00', $this->price($product)['regular_price']);
        $notice = get_transient('wcqpe_notice_' . $admin);
        $this->assertSame('error', $notice['type']);

        // Stale original (price changed elsewhere after page load) is a conflict.
        $wcProduct = wc_get_product($product);
        $wcProduct->set_regular_price('130000');
        $wcProduct->save();
        $result = Quick_Edit::save([[
            'product_id' => $product,
            'variation_id' => 0,
            'regular_price' => '140000',
            'sale_price' => '110000',
            'original_regular' => '120000',
            'original_sale' => '110000',
        ]], $admin);
        $this->assertSame(0, $result['saved']);
        $this->assertSame(1, $result['conflicts']);
        $this->assertSame('130000', $this->price($product)['regular_price']);
    }

    public function testImportFlowPreviewsAppliesAndDetectsConflicts(): void
    {
        $admin = $this->makeAdminUser();
        $simple = $this->makeProduct(['name' => 'CSV Simple', 'regular_price' => '100000', 'sku' => 'CSV-SKU-1']);
        $variable = $this->makeVariableProduct('CSV Variable');
        $variationId = $variable['variations'][0];

        $csv = "product_id,variation_id,sku,regular_price,sale_price\n"
            . "{$simple},0,,120000,110000\n"
            . ",{$variationId},,150000,140000\n"
            . "999999,0,,1000,\n";
        $_POST = [
            '_wcqpe_nonce' => wp_create_nonce('wcqpe_import_preview'),
            'csv_text' => $csv,
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Import::handlePreview();
        });
        $this->assertSame('wcqpe-import', $this->redirectQuery($url)['page'] ?? '');
        $stored = get_transient(Admin_Import::PREVIEW_PREFIX . $admin);
        $this->assertIsArray($stored);
        $this->assertNotEmpty($stored['token']);
        $this->assertSame(4, count($stored['plan']['items']));
        $this->assertSame(1, (int) $stored['plan']['skipped_rows']);
        $this->assertSame('100000', $this->price($simple)['regular_price'], 'preview must not change prices');

        $_POST = [
            '_wcqpe_nonce' => wp_create_nonce('wcqpe_import_apply'),
            'preview_token' => (string) $stored['token'],
        ];
        $noConfirm = $this->captureRedirect(static function (): void {
            Admin_Import::handleApply();
        });
        $this->assertSame('wcqpe-import', $this->redirectQuery($noConfirm)['page'] ?? '');
        $this->assertSame(0, (int) Operations::query(['type' => 'import'])['total']);

        $_POST['confirm_import'] = '1';
        $applied = $this->captureRedirect(static function (): void {
            Admin_Import::handleApply();
        });
        $opId = (int) ($this->redirectQuery($applied)['operation_id'] ?? 0);
        $this->assertGreaterThan(0, $opId);
        $this->assertSame('import', Operations::get($opId)->type);
        $result = Operations::processChunk($opId, 'import-worker', 20);
        $this->assertSame('completed', $result['status']);
        $this->assertSame('120000.00', $this->price($simple)['regular_price']);
        $this->assertSame('110000.00', $this->price($simple)['sale_price']);
        $this->assertSame('150000.00', $this->price($variable['parent'], $variationId)['regular_price']);
        $this->assertSame('140000.00', $this->price($variable['parent'], $variationId)['sale_price']);
        $this->assertSame(4, History::query(['source' => 'import'])['total']);

        // A value changed after the plan is marked as conflict, not overwritten.
        $plan = \WCQPE\Import::buildPlan("product_id,regular_price\n{$simple},130000\n");
        $this->assertTrue($plan['ok']);
        $opId2 = (int) Operations::createFromImportPlan($plan, $admin)['id'];
        $wcProduct = wc_get_product($simple);
        $wcProduct->set_regular_price('135000');
        $wcProduct->save();
        $conflict = Operations::processChunk($opId2, 'import-worker-2', 10);
        $this->assertSame('needs_review', $conflict['status']);
        $this->assertSame('135000', $this->price($simple)['regular_price']);
    }
}
