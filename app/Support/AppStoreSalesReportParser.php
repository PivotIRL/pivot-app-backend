<?php

namespace App\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * Reads an App Store Connect daily sales summary report (tab separated text).
 *
 * It either returns a complete count or throws: a report that cannot be fully
 * understood must never produce a smaller number than the real one.
 */
class AppStoreSalesReportParser
{
    /** Product Type Identifiers of first-time app downloads. Updates and re-downloads are other codes. */
    private const FIRST_TIME_DOWNLOAD_TYPES = ['1', '1F', '1T'];

    private const APP_ID = 'Apple Identifier';

    private const TYPE = 'Product Type Identifier';

    private const UNITS = 'Units';

    /**
     * Total first-time download units of one app. Negative units (refunds) are subtracted.
     *
     * @return int|float An int for a whole total, a float if Apple sends fractional units.
     */
    public static function firstTimeDownloads(string $report, string $appId): int|float
    {
        if (trim($appId) === '') {
            throw new InvalidArgumentException('An app ID is required to read a sales report.');
        }

        // Remove a possible byte order mark. Lines are not trimmed: trailing tabs are empty columns.
        $lines = preg_split('/\r\n|\n|\r/', preg_replace('/^\xEF\xBB\xBF/', '', $report));
        $header = array_map('trim', explode("\t", array_shift($lines)));
        $positions = self::positions($header);

        // Units have up to two decimals, so add them as whole hundredths to avoid rounding errors.
        $hundredths = 0;

        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }

            $lineNumber = $index + 2;
            $values = explode("\t", $line);

            if (count($values) !== count($header)) {
                throw new RuntimeException("Sales report line {$lineNumber} has a wrong number of columns.");
            }

            if (trim($values[$positions[self::APP_ID]]) !== trim($appId)
                || ! in_array(trim($values[$positions[self::TYPE]]), self::FIRST_TIME_DOWNLOAD_TYPES, true)) {
                continue;
            }

            $hundredths += self::hundredths(trim($values[$positions[self::UNITS]]), $lineNumber);
        }

        return $hundredths % 100 === 0 ? intdiv($hundredths, 100) : $hundredths / 100;
    }

    /** @return array<string, int> Position of each required column, found by its header name. */
    private static function positions(array $header): array
    {
        $positions = [];

        foreach ([self::APP_ID, self::TYPE, self::UNITS] as $column) {
            $found = array_keys($header, $column, true);

            if (count($found) !== 1) {
                throw new RuntimeException("Sales report must have exactly one [{$column}] column.");
            }

            $positions[$column] = $found[0];
        }

        return $positions;
    }

    private static function hundredths(string $units, int $lineNumber): int
    {
        if (! preg_match('/^(-?)(?=\.?\d)(\d{0,15})(?:\.(\d{1,2}))?$/', $units, $parts)) {
            throw new RuntimeException("Sales report line {$lineNumber} has an invalid Units value.");
        }

        $value = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');

        return $parts[1] === '-' ? -$value : $value;
    }
}
