<?php
/**
 * Fast single/list price editing: validates submitted before/after values,
 * detects concurrent changes, saves WooCommerce prices and writes history.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Quick_Edit
{
    /**
     * Builds one editable row for a loaded simple product or variation.
     *
     * @return array<string, mixed>|null
     */
    public static function rowFor(int $productId, int $variationId = 0): ?array
    {
        $product = Products::load($productId, $variationId);
        if (!$product instanceof \WC_Product) {
            return null;
        }
        $snapshot = Products::snapshot($product);
        return [
            'product_id' => $productId,
            'variation_id' => $variationId,
            'name' => Products::label($productId, $variationId),
            'sku' => $product->get_sku(),
            'type' => $variationId > 0 ? 'variation' : $product->get_type(),
            'regular_price' => $snapshot['regular_price'],
            'sale_price' => $snapshot['sale_price'],
            'sale_from' => $snapshot['sale_from'],
            'sale_to' => $snapshot['sale_to'],
        ];
    }

    /**
     * Saves submitted quick-edit rows.
     *
     * Each row: product_id, variation_id, regular_price, sale_price,
     * original_regular, original_sale. Only fields that differ from their
     * original are written. If the live price no longer equals the original
     * value, the row is skipped as a conflict.
     *
     * @param array<int, mixed> $rows
     * @return array{saved:int, fields:int, unchanged:int, conflicts:int, failed:int, messages:array<int, string>}
     */
    public static function save(array $rows, int $userId): array
    {
        $result = ['saved' => 0, 'fields' => 0, 'unchanged' => 0, 'conflicts' => 0, 'failed' => 0, 'messages' => []];
        $decimals = Products::priceDecimals();
        $cap = user_can($userId, Admin::CAP_RESTORE) ? null : ((float) get_option(Install::OPTION_MAX_PERCENT, '0') ?: null);
        $seen = [];
        foreach (array_slice($rows, 0, 500) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productId = (int) ($row['product_id'] ?? 0);
            $variationId = max(0, (int) ($row['variation_id'] ?? 0));
            if ($productId <= 0) {
                continue;
            }
            $key = $productId . ':' . $variationId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $label = Products::label($productId, $variationId);

            $product = Products::load($productId, $variationId);
            if (!$product instanceof \WC_Product) {
                $result['failed']++;
                $result['messages'][] = sprintf(/* translators: %s: product label. */ __('%s: محصول پیدا نشد یا حذف شده است.', 'woo-quick-price-editor'), $label);
                continue;
            }
            $current = Products::snapshot($product, $decimals);
            $regularRaw = trim((string) ($row['regular_price'] ?? ''));
            $saleRaw = trim((string) ($row['sale_price'] ?? ''));
            $originalRegular = array_key_exists('original_regular', $row)
                ? Pricing::normalizePrice(Products::cleanNumberInput((string) ($row['original_regular'] ?? '')), $decimals)
                : $current['regular_price'];
            $originalSale = array_key_exists('original_sale', $row)
                ? Pricing::normalizePrice(Products::cleanNumberInput((string) ($row['original_sale'] ?? '')), $decimals)
                : $current['sale_price'];

            $newRegular = $regularRaw === '' ? '' : Pricing::normalizePrice(Products::cleanNumberInput($regularRaw), $decimals);
            $newSale = $saleRaw === '' ? '' : Pricing::normalizePrice(Products::cleanNumberInput($saleRaw), $decimals);

            $error = '';
            if ($regularRaw === '') {
                if ($originalRegular !== '') {
                    $error = __('قیمت عادی باید عدد معتبر و نامنفی باشد.', 'woo-quick-price-editor');
                }
            } elseif ($newRegular === '' || $newRegular === false) {
                $error = __('قیمت عادی باید عدد معتبر و نامنفی باشد.', 'woo-quick-price-editor');
            } elseif ($saleRaw !== '' && ($newSale === '' || $newSale === false)) {
                $error = __('قیمت فروش باید عدد معتبر و نامنفی باشد یا خالی بماند.', 'woo-quick-price-editor');
            } elseif ($newSale !== '' && $newRegular === '') {
                $error = __('برای ثبت قیمت فروش، قیمت عادی باید ثبت شده باشد.', 'woo-quick-price-editor');
            } elseif ($newSale !== '' && $newRegular !== '' && (float) $newSale >= (float) $newRegular) {
                $error = __('قیمت فروش باید کمتر از قیمت عادی باشد.', 'woo-quick-price-editor');
            }
            if ($error !== '') {
                $result['failed']++;
                $result['messages'][] = sprintf(/* translators: 1: product label, 2: error. */ __('%1$s: %2$s', 'woo-quick-price-editor'), $label, $error);
                continue;
            }

            $changes = [];
            if (!Pricing::sameValue($newRegular, $originalRegular, $decimals)) {
                $changes['regular_price'] = $newRegular;
            }
            if (!Pricing::sameValue($newSale, $originalSale, $decimals)) {
                $changes['sale_price'] = $newSale;
            }
            if ($changes === []) {
                $result['unchanged']++;
                continue;
            }
            if ($cap !== null && $cap > 0) {
                foreach ($changes as $field => $value) {
                    if (Pricing::exceedsDecreaseCap($current[$field], $value, $cap, $decimals)) {
                        $error = Admin::capMessage($cap);
                        break;
                    }
                }
                if ($error !== '') {
                    $result['failed']++;
                    $result['messages'][] = sprintf(/* translators: 1: product label, 2: error. */ __('%1$s: %2$s', 'woo-quick-price-editor'), $label, $error);
                    continue;
                }
            }
            $conflict = null;
            if (!Pricing::sameValue($current['regular_price'], $originalRegular, $decimals)
                || !Pricing::sameValue($current['sale_price'], $originalSale, $decimals)) {
                $conflict = __('قیمت این محصول از زمان بارگذاری صفحه تغییر کرده است؛ برای جلوگیری از بازنویسی، تغییر ذخیره نشد. صفحه را تازه کنید.', 'woo-quick-price-editor');
            }
            if ($conflict === null) {
                $conflict = Operations::conflictForTarget($productId, $variationId, 0, 'quick');
            }
            if ($conflict !== null) {
                $result['conflicts']++;
                $result['messages'][] = sprintf(/* translators: 1: product label, 2: reason. */ __('%1$s: %2$s', 'woo-quick-price-editor'), $label, $conflict);
                continue;
            }

            $applied = [];
            try {
                if (isset($changes['regular_price'])) {
                    $product->set_regular_price($changes['regular_price']);
                }
                if (array_key_exists('sale_price', $changes)) {
                    $product->set_sale_price($changes['sale_price']);
                }
                $product->save();
                $applied = $changes;
            } catch (\Throwable $exception) {
                $result['failed']++;
                $result['messages'][] = sprintf(/* translators: 1: product label, 2: error. */ __('%1$s: ذخیره ناموفق بود (%2$s).', 'woo-quick-price-editor'), $label, Operations::cleanError($exception->getMessage()));
                continue;
            }

            $historyFailed = false;
            foreach ($applied as $field => $value) {
                $historyId = History::log([
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'field' => $field,
                    'old_value' => $current[$field],
                    'new_value' => $value,
                    'changed_at' => Plugin::nowUtc(),
                    'actor_id' => $userId,
                    'source' => 'quick',
                ]);
                if ($historyId <= 0) {
                    $historyFailed = true;
                    break;
                }
                $result['fields']++;
            }
            if ($historyFailed) {
                // Roll back the price so no change stays without a history row.
                try {
                    $product->set_regular_price($current['regular_price']);
                    $product->set_sale_price($current['sale_price']);
                    $product->save();
                } catch (\Throwable $exception) {
                    // Ignore rollback failure; the failure is reported below.
                }
                $result['failed']++;
                $result['messages'][] = sprintf(/* translators: %s: product label. */ __('%s: ثبت تاریخچه ناموفق بود؛ تغییر قیمت برگردانده شد.', 'woo-quick-price-editor'), $label);
                continue;
            }
            $result['saved']++;
        }
        if ($result['saved'] > 0) {
            Events::log('quick_edit_saved', sprintf(
                /* translators: 1: product count, 2: field count. */
                __('ویرایش سریع: قیمت %1$d محصول (%2$d فیلد) ذخیره شد.', 'woo-quick-price-editor'),
                $result['saved'],
                $result['fields']
            ), ['saved' => $result['saved'], 'fields' => $result['fields']]);
        }
        return $result;
    }
}
