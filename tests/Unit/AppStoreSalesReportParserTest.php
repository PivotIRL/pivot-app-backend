<?php

namespace Tests\Unit;

use App\Support\AppStoreSalesReportParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** All rows are made up. Only the column names and product type codes come from real reports. */
class AppStoreSalesReportParserTest extends TestCase
{
    private const APP = '6760004980';

    /** The 28 columns seen in real version 1_0 reports. */
    private const COLUMNS = [
        'Provider', 'Provider Country', 'SKU', 'Developer', 'Title', 'Version', 'Product Type Identifier',
        'Units', 'Developer Proceeds', 'Begin Date', 'End Date', 'Customer Currency', 'Country Code',
        'Currency of Proceeds', 'Apple Identifier', 'Customer Price', 'Promo Code', 'Parent Identifier',
        'Subscription', 'Period', 'Category', 'CMB', 'Device', 'Supported Platforms', 'Proceeds Reason',
        'Preserved Pricing', 'Client', 'Order Type',
    ];

    private static function row(string $type, string $units, string $appId = self::APP, array $columns = self::COLUMNS): string
    {
        $values = ['Apple Identifier' => $appId, 'Product Type Identifier' => $type, 'Units' => $units];

        // Unused columns stay empty, so rows end with tabs like real reports can.
        return implode("\t", array_map(fn (string $column) => $values[$column] ?? '', $columns));
    }

    private static function report(string ...$rows): string
    {
        return implode("\n", [implode("\t", self::COLUMNS), ...$rows])."\n";
    }

    private function total(string $report): int|float
    {
        return AppStoreSalesReportParser::firstTimeDownloads($report, self::APP);
    }

    public function test_it_counts_only_first_time_download_types(): void
    {
        $report = self::report(
            self::row('1', '5'),
            self::row('1F', '7'),
            self::row('1T', '2'),
            self::row('3', '100'),
            self::row('3F', '100'),
            self::row('7', '100'),
            self::row('7F', '100'),
            self::row('IAY', '100'),
            self::row('F1', '100'),
        );

        $this->assertSame(14, $this->total($report));
    }

    public function test_it_ignores_other_apps(): void
    {
        $report = self::report(
            self::row('1F', '3'),
            self::row('1F', '50', '1111111111'),
            self::row('1F', '50', '67600049800'),
            self::row('1F', '50', ''),
        );

        $this->assertSame(3, $this->total($report));
    }

    public function test_it_finds_columns_by_name_in_any_order(): void
    {
        $columns = ['Units', 'New Column', 'Apple Identifier', 'Product Type Identifier'];
        $report = implode("\t", $columns)."\n".self::row('1F', '4', self::APP, $columns)."\n";

        $this->assertSame(4, $this->total($report));
    }

    public function test_it_accepts_windows_line_endings_byte_order_mark_padding_and_blank_lines(): void
    {
        $report = "\xEF\xBB\xBF".self::report(self::row(' 1F ', ' 6 ', ' '.self::APP.' '), '', self::row('1', '1'));

        $this->assertSame(7, $this->total(str_replace("\n", "\r\n", $report)));
    }

    public function test_quotes_in_a_title_do_not_merge_lines(): void
    {
        $quoted = explode("\t", self::row('1F', '2'));
        $quoted[array_search('Title', self::COLUMNS, true)] = 'Pivot "IRL';

        $this->assertSame(5, $this->total(self::report(implode("\t", $quoted), self::row('1F', '3'))));
    }

    public function test_report_without_matching_rows_counts_zero(): void
    {
        $this->assertSame(0, $this->total(self::report()));
        $this->assertSame(0, $this->total(self::report(self::row('7F', '9'))));
    }

    public function test_negative_units_are_subtracted(): void
    {
        $this->assertSame(3, $this->total(self::report(self::row('1F', '5'), self::row('1F', '-2'))));
        $this->assertSame(-1, $this->total(self::report(self::row('1', '-1'))));
    }

    public function test_decimal_units_are_added_exactly(): void
    {
        // Apple documents Units with two decimals.
        $this->assertSame(3, $this->total(self::report(self::row('1F', '3.00'))));
        $this->assertSame(2.75, $this->total(self::report(self::row('1F', '1.5'), self::row('1', '1.25'))));
        $this->assertSame(0.3, $this->total(self::report(self::row('1F', '0.1'), self::row('1F', '.20'))));
        $this->assertSame(-0.5, $this->total(self::report(self::row('1F', '-0.50'))));
    }

    public static function invalidUnits(): array
    {
        return [[''], ['abc'], ['1,000'], ['1.234'], ['1e3'], ['--1'], ['-'], ['.'], ['9999999999999999']];
    }

    #[DataProvider('invalidUnits')]
    public function test_invalid_units_on_a_counted_row_are_rejected(string $units): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('line 3 has an invalid Units value');

        $this->total(self::report(self::row('1F', '1'), self::row('1F', $units)));
    }

    public function test_units_of_rows_that_are_not_counted_do_not_matter(): void
    {
        $this->assertSame(1, $this->total(self::report(self::row('7F', 'abc'), self::row('1F', '1'))));
    }

    public function test_rows_with_missing_or_extra_columns_reject_the_whole_report(): void
    {
        $good = self::row('1F', '1');

        foreach (["1F\t5", $good."\textra", substr($good, 0, strrpos($good, "\t"))] as $malformed) {
            try {
                $this->total(self::report($good, $malformed));
                $this->fail('A malformed row was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('line 3 has a wrong number of columns', $exception->getMessage());
            }
        }
    }

    public static function requiredColumns(): array
    {
        return [['Apple Identifier'], ['Product Type Identifier'], ['Units']];
    }

    #[DataProvider('requiredColumns')]
    public function test_a_missing_required_column_is_rejected(string $column): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("[{$column}]");

        $this->total(implode("\t", array_diff(self::COLUMNS, [$column]))."\n");
    }

    public function test_a_repeated_required_column_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);

        $this->total(implode("\t", [...self::COLUMNS, 'Units'])."\n");
    }

    public function test_empty_or_non_report_text_is_rejected(): void
    {
        foreach (['', "\n", '<html>maintenance</html>'] as $text) {
            try {
                $this->total($text);
                $this->fail('Text that is not a report was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('column', $exception->getMessage());
            }
        }
    }

    public function test_an_app_id_is_required(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AppStoreSalesReportParser::firstTimeDownloads(self::report(), '');
    }
}
