<?php

namespace App\Support;

/** Helpers for CSV files that are opened in Excel. */
class Csv
{
    /**
     * Stops "formula injection": text that starts with = + - @ (or a tab / line break) would be run by Excel
     * as a formula. Such text gets a leading apostrophe, which Excel shows as plain text. Numbers are left alone.
     */
    public static function safe(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && !is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }

        return $value;
    }

    public static function row($handle, array $fields): void
    {
        fputcsv($handle, array_map([self::class, 'safe'], $fields));
    }
}
