<?php
/**
 * Pure pricing rule engine: validation, computation and value comparison.
 *
 * This class has no WordPress or WooCommerce dependency so it can be fully
 * unit-tested in isolation.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Pricing
{
    public const FIELDS = ['regular_price', 'sale_price'];
    public const MODES = ['percent_increase', 'percent_decrease', 'fixed_increase', 'fixed_decrease', 'set'];
    public const ROUNDINGS = ['none', 'nearest_1000', 'nearest_5000', 'nearest_10000', 'nearest_100000', 'end_999', 'end_9', 'end_90'];
    public const MAX_PERCENT = 10000.0;
    public const MAX_AMOUNT = 1000000000000.0;

    /**
     * @param mixed $input
     * @return array{ok:bool, rule?:array{field:string, mode:string, amount:float}, error?:string}
     */
    public static function normalizeRule($input): array
    {
        if (!is_array($input)) {
            return ['ok' => false, 'error' => __('قاعده قیمت‌گذاری نامعتبر است.', 'woo-quick-price-editor')];
        }
        $field = isset($input['field']) && is_scalar($input['field']) ? (string) $input['field'] : '';
        $mode = isset($input['mode']) && is_scalar($input['mode']) ? (string) $input['mode'] : '';
        $amountRaw = $input['amount'] ?? null;
        $rounding = isset($input['rounding']) && is_scalar($input['rounding']) ? (string) $input['rounding'] : 'none';

        if (!in_array($field, self::FIELDS, true)) {
            return ['ok' => false, 'error' => __('نوع قیمت (عادی یا فروش) معتبر نیست.', 'woo-quick-price-editor')];
        }
        if (!in_array($mode, self::MODES, true)) {
            return ['ok' => false, 'error' => __('روش قیمت‌گذاری معتبر نیست.', 'woo-quick-price-editor')];
        }
        if (is_array($amountRaw) || is_object($amountRaw) || $amountRaw === null || !is_scalar($amountRaw)) {
            return ['ok' => false, 'error' => __('مقدار قیمت‌گذاری را وارد کنید.', 'woo-quick-price-editor')];
        }
        $amountText = trim((string) $amountRaw);
        if ($amountText === '' || !is_numeric($amountText)) {
            return ['ok' => false, 'error' => __('مقدار قیمت‌گذاری باید عدد معتبر باشد.', 'woo-quick-price-editor')];
        }
        $amount = (float) $amountText;
        if (!is_finite($amount) || $amount < 0) {
            return ['ok' => false, 'error' => __('مقدار قیمت‌گذاری نمی‌تواند منفی یا نامحدود باشد.', 'woo-quick-price-editor')];
        }
        $isPercent = str_starts_with($mode, 'percent_');
        if ($isPercent && $amount > self::MAX_PERCENT) {
            return ['ok' => false, 'error' => __('درصد واردشده بیش از حد مجاز است.', 'woo-quick-price-editor')];
        }
        if ($mode === 'percent_decrease' && $amount >= 100) {
            return ['ok' => false, 'error' => __('درصد کاهش باید کمتر از ۱۰۰ باشد.', 'woo-quick-price-editor')];
        }
        if (!$isPercent && $amount > self::MAX_AMOUNT) {
            return ['ok' => false, 'error' => __('مبلغ واردشده بیش از حد مجاز است.', 'woo-quick-price-editor')];
        }
        if (!in_array($rounding, self::ROUNDINGS, true)) {
            return ['ok' => false, 'error' => __('روش رند کردن قیمت معتبر نیست.', 'woo-quick-price-editor')];
        }
        return [
            'ok' => true,
            'rule' => [
                'field' => $field,
                'mode' => $mode,
                'amount' => round($amount, 4, PHP_ROUND_HALF_UP),
                'rounding' => $rounding,
            ],
        ];
    }

    public static function roundingLabel(string $rounding): string
    {
        $map = [
            'none' => __('بدون رند کردن', 'woo-quick-price-editor'),
            'nearest_1000' => __('نزدیک‌ترین ۱٬۰۰۰', 'woo-quick-price-editor'),
            'nearest_5000' => __('نزدیک‌ترین ۵٬۰۰۰', 'woo-quick-price-editor'),
            'nearest_10000' => __('نزدیک‌ترین ۱۰٬۰۰۰', 'woo-quick-price-editor'),
            'nearest_100000' => __('نزدیک‌ترین ۱۰۰٬۰۰۰', 'woo-quick-price-editor'),
            'end_999' => __('پایان با ۹۹۹', 'woo-quick-price-editor'),
            'end_9' => __('پایان با ۹', 'woo-quick-price-editor'),
            'end_90' => __('پایان با ۹۰', 'woo-quick-price-editor'),
        ];
        return $map[$rounding] ?? $rounding;
    }

    /**
     * Applies the selected display-friendly rounding to a computed price.
     */
    public static function applyRounding(float $value, string $rounding): float
    {
        if ($value < 0 || !is_finite($value)) {
            return $value;
        }
        $nearest = [
            'nearest_1000' => 1000.0,
            'nearest_5000' => 5000.0,
            'nearest_10000' => 10000.0,
            'nearest_100000' => 100000.0,
        ];
        if (isset($nearest[$rounding])) {
            $step = $nearest[$rounding];
            $rounded = round($value / $step, 0, PHP_ROUND_HALF_UP) * $step;
            // Never round a positive price down to zero.
            return $value > 0 ? max($step, $rounded) : $rounded;
        }
        return match ($rounding) {
            'end_999' => max(999.0, floor($value / 1000) * 1000 + 999),
            'end_9' => max(9.0, floor($value / 10) * 10 + 9),
            'end_90' => max(90.0, floor($value / 100) * 100 + 90),
            default => $value,
        };
    }

    public static function fieldLabel(string $field): string
    {
        return $field === 'sale_price'
            ? __('قیمت فروش', 'woo-quick-price-editor')
            : __('قیمت عادی', 'woo-quick-price-editor');
    }

    public static function modeLabel(string $mode): string
    {
        $map = [
            'percent_increase' => __('افزایش درصدی', 'woo-quick-price-editor'),
            'percent_decrease' => __('کاهش درصدی', 'woo-quick-price-editor'),
            'fixed_increase' => __('افزایش مبلغ ثابت', 'woo-quick-price-editor'),
            'fixed_decrease' => __('کاهش مبلغ ثابت', 'woo-quick-price-editor'),
            'set' => __('تنظیم مقدار ثابت', 'woo-quick-price-editor'),
        ];
        return $map[$mode] ?? $mode;
    }

    public static function ruleSummary(array $rule): string
    {
        $normalized = self::normalizeRule($rule);
        if (empty($normalized['ok'])) {
            return __('قاعده نامعتبر', 'woo-quick-price-editor');
        }
        $clean = $normalized['rule'];
        $amount = rtrim(rtrim(number_format((float) $clean['amount'], 4, '.', ''), '0'), '.');
        if ($amount === '') {
            $amount = '0';
        }
        if ($clean['mode'] === 'set') {
            /* translators: 1: price field, 2: amount. */
            $summary = sprintf(__('%1$s ← مقدار ثابت %2$s', 'woo-quick-price-editor'), self::fieldLabel($clean['field']), $amount);
        } else {
            $suffix = str_starts_with($clean['mode'], 'percent_') ? '%' : '';
            /* translators: 1: price field, 2: operation mode, 3: amount with optional percent sign. */
            $summary = sprintf(__('%1$s: %2$s (%3$s)', 'woo-quick-price-editor'), self::fieldLabel($clean['field']), self::modeLabel($clean['mode']), $amount . $suffix);
        }
        $rounding = (string) ($clean['rounding'] ?? 'none');
        if ($rounding !== 'none') {
            /* translators: 1: rule summary, 2: rounding label. */
            $summary = sprintf(__('%1$s · رند کردن: %2$s', 'woo-quick-price-editor'), $summary, self::roundingLabel($rounding));
        }
        return $summary;
    }

    public static function normalizePrice($value, int $decimals = 2): string
    {
        $decimals = max(0, min(8, $decimals));
        if ($value === null) {
            return '';
        }
        if (is_bool($value) || is_array($value) || is_object($value)) {
            return '';
        }
        $text = trim((string) $value);
        if ($text === '' || !is_numeric($text)) {
            return '';
        }
        $number = (float) $text;
        if (!is_finite($number) || $number < 0) {
            return '';
        }
        $rounded = round($number, $decimals, PHP_ROUND_HALF_UP);
        if ($rounded == 0.0) {
            $rounded = 0.0;
        }
        return number_format($rounded, $decimals, '.', '');
    }

    public static function sameValue($a, $b, int $decimals = 2): bool
    {
        $left = self::normalizePrice($a, $decimals);
        $right = self::normalizePrice($b, $decimals);
        if ($left === '' || $right === '') {
            return $left === $right;
        }
        return abs((float) $left - (float) $right) < 0.0000001;
    }

    /**
     * Computes the new value for a single price field.
     *
     * @param mixed $current
     * @param array<string, mixed> $rule
     * @return array{ok:bool, value?:string, changed?:bool, clamped?:bool, error?:string}
     */
    public static function compute($current, array $rule, int $decimals = 2): array
    {
        $cleanResult = self::normalizeRule($rule);
        if (empty($cleanResult['ok'])) {
            return ['ok' => false, 'error' => (string) ($cleanResult['error'] ?? __('قاعده قیمت‌گذاری نامعتبر است.', 'woo-quick-price-editor'))];
        }
        $clean = $cleanResult['rule'];
        $decimals = max(0, min(8, $decimals));
        $mode = $clean['mode'];
        $amount = (float) $clean['amount'];
        $rounding = (string) ($clean['rounding'] ?? 'none');

        if ($mode === 'set') {
            $target = self::applyRounding($amount, $rounding);
            $target = round($target, $decimals, PHP_ROUND_HALF_UP);
            $newValue = self::normalizePrice(number_format($target, max($decimals, 4), '.', ''), $decimals);
            $before = self::normalizePrice($current, $decimals);
            return [
                'ok' => true,
                'value' => $newValue,
                'changed' => !self::sameValue($before, $newValue, $decimals),
                'clamped' => false,
            ];
        }

        $base = self::normalizePrice($current, $decimals);
        if ($base === '') {
            return ['ok' => false, 'error' => __('برای این نوع عملیات، قیمت فعلی محصول باید ثبت شده باشد.', 'woo-quick-price-editor')];
        }
        $baseNumber = (float) $base;
        $isDecrease = in_array($mode, ['percent_decrease', 'fixed_decrease'], true);
        $isIncrease = in_array($mode, ['percent_increase', 'fixed_increase'], true);
        $computed = match ($mode) {
            'percent_increase' => $baseNumber * (1 + ($amount / 100)),
            'percent_decrease' => $baseNumber * (1 - ($amount / 100)),
            'fixed_increase' => $baseNumber + $amount,
            'fixed_decrease' => $baseNumber - $amount,
            default => $baseNumber,
        };
        if ($isDecrease && $baseNumber > 0 && $computed <= 0) {
            return ['ok' => false, 'error' => __('نتیجه کاهش صفر یا منفی می‌شود؛ مقدار کاهش را کم‌تر کنید.', 'woo-quick-price-editor')];
        }
        $beforeRounding = $computed;
        $computed = self::applyRounding($computed, $rounding);
        if (!is_finite($computed) || $computed > self::MAX_AMOUNT * 100) {
            return ['ok' => false, 'error' => __('نتیجه محاسبه قیمت معتبر نیست.', 'woo-quick-price-editor')];
        }
        $newValue = self::normalizePrice($computed, $decimals);
        if ($newValue === '') {
            return ['ok' => false, 'error' => __('نتیجه محاسبه قیمت معتبر نیست.', 'woo-quick-price-editor')];
        }
        $newNumber = (float) $newValue;
        if ($isDecrease && $baseNumber > 0 && $beforeRounding < $baseNumber) {
            if ($newNumber <= 0.0) {
                return ['ok' => false, 'error' => __('نتیجه کاهش صفر می‌شود؛ مقدار کاهش را تغییر دهید.', 'woo-quick-price-editor')];
            }
            if ($newNumber >= $baseNumber) {
                return ['ok' => false, 'error' => __('رند کردن، قیمت را به مقدار قبل یا بیشتر برمی‌گرداند؛ روش رند کردن را تغییر دهید.', 'woo-quick-price-editor')];
            }
        }
        if ($isIncrease && $beforeRounding > $baseNumber && $newNumber <= $baseNumber) {
            return ['ok' => false, 'error' => __('رند کردن، قیمت را به مقدار قبل یا کمتر برمی‌گرداند؛ روش رند کردن را تغییر دهید.', 'woo-quick-price-editor')];
        }
        return [
            'ok' => true,
            'value' => $newValue,
            'changed' => !self::sameValue($base, $newValue, $decimals),
            'clamped' => false,
        ];
    }

    /**
     * Percentage decrease between two prices (0 when not a decrease).
     *
     * @param mixed $from
     * @param mixed $to
     */
    public static function decreasePercent($from, $to, int $decimals = 2): float
    {
        $start = self::normalizePrice($from, $decimals);
        $end = self::normalizePrice($to, $decimals);
        if ($start === '' || $end === '' || (float) $start <= 0 || (float) $end >= (float) $start) {
            return 0.0;
        }
        return (((float) $start - (float) $end) / (float) $start) * 100;
    }

    /**
     * True when the effective price decrease exceeds the configured cap.
     *
     * @param mixed $from
     * @param mixed $to
     */
    public static function exceedsDecreaseCap($from, $to, ?float $cap, int $decimals = 2): bool
    {
        if ($cap === null || $cap <= 0) {
            return false;
        }
        return self::decreasePercent($from, $to, $decimals) > $cap + 0.0001;
    }

    /**
     * Computes a rule against a normalized product price snapshot.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $rule
     * @return array{ok:bool, field?:string, from?:string, to?:string, changed?:bool, clamped?:bool, error?:string}
     */
    public static function computeForSnapshot(array $snapshot, array $rule, int $decimals = 2): array
    {
        $cleanResult = self::normalizeRule($rule);
        if (empty($cleanResult['ok'])) {
            return ['ok' => false, 'error' => (string) ($cleanResult['error'] ?? __('قاعده قیمت‌گذاری نامعتبر است.', 'woo-quick-price-editor'))];
        }
        $clean = $cleanResult['rule'];
        $field = $clean['field'];
        $from = self::normalizePrice($snapshot[$field] ?? '', $decimals);
        $result = self::compute($from, $clean, $decimals);
        if (empty($result['ok'])) {
            return ['ok' => false, 'error' => (string) ($result['error'] ?? __('محاسبه قیمت ناموفق بود.', 'woo-quick-price-editor'))];
        }
        $to = (string) $result['value'];
        if ($field === 'sale_price') {
            $regular = self::normalizePrice($snapshot['regular_price'] ?? '', $decimals);
            if ($to !== '' && $regular !== '' && (float) $to >= (float) $regular) {
                return ['ok' => false, 'error' => __('قیمت فروش باید کمتر از قیمت عادی باشد.', 'woo-quick-price-editor')];
            }
        }
        if ($field === 'regular_price') {
            $sale = self::normalizePrice($snapshot['sale_price'] ?? '', $decimals);
            if ($to !== '' && $sale !== '' && (float) $sale >= (float) $to) {
                return ['ok' => false, 'error' => __('قیمت فروش فعلی از قیمت عادی جدید کمتر نیست؛ ابتدا قیمت فروش را اصلاح یا حذف کنید.', 'woo-quick-price-editor')];
            }
        }
        return [
            'ok' => true,
            'field' => $field,
            'from' => $from,
            'to' => $to,
            'changed' => !self::sameValue($from, $to, $decimals),
            'clamped' => (bool) ($result['clamped'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $rule
     */
    public static function ruleHash(array $rule): string
    {
        $cleanResult = self::normalizeRule($rule);
        $clean = !empty($cleanResult['ok']) ? $cleanResult['rule'] : $rule;
        $normalized = [
            'field' => (string) ($clean['field'] ?? ''),
            'mode' => (string) ($clean['mode'] ?? ''),
            'amount' => number_format((float) ($clean['amount'] ?? 0), 4, '.', ''),
            'rounding' => (string) ($clean['rounding'] ?? 'none'),
        ];
        return hash('sha256', (string) json_encode($normalized));
    }
}
