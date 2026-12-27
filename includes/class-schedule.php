<?php
/**
 * Store-timezone time helpers shared by history and reports.
 *
 * @package WCQPE
 */

declare(strict_types=1);

namespace WCQPE;

if (!defined('ABSPATH')) {
    exit;
}

final class Schedule
{
    public static function formatForStore(string $utc): string
    {
        $local = self::fromUtc($utc, function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC'));
        return $local !== '' ? $local : $utc;
    }

    /**
     * Converts a stored UTC datetime to the store timezone string, or '' when
     * the value is not a valid UTC datetime.
     */
    public static function fromUtc(string $utc, \DateTimeZone $timezone): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d H:i:s') !== $utc) {
            return '';
        }
        return $date->setTimezone($timezone)->format('Y-m-d H:i:s');
    }

    /**
     * Converts a store-local `Y-m-d H:i:s` value to a UTC string, or null when
     * the value is not a real local time (for example in a DST gap).
     */
    public static function toUtc(string $local, \DateTimeZone $timezone): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, $timezone);
        if (!$date || $date->format('Y-m-d H:i:s') !== $local) {
            return null;
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
