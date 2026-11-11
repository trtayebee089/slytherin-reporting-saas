<?php

namespace Tests\Unit;

use App\Support\CsvWriter;
use App\Support\Import\ValueParser;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ImportParsingTest extends TestCase
{
    public static function money(): array
    {
        return [
            ['1234.56', '1234.56'], ['1,234.56', '1234.56'], ['$1,234.50', '1234.5'], ['(12.50)', '-12.5'], ['-$12', '-12'],
            ['CA$7', '7'], ['12 EUR', '12'], ['0', '0'], ['-0', '0'], [12, '12'], [0.1 + 0.2, '0.3'], ['1.23456', '1.2346'], ['007.10', '7.1'],
        ];
    }

    #[DataProvider('money')]
    public function test_money_is_parsed_exactly(mixed $in, string $out): void
    {
        $this->assertSame($out, ValueParser::money($in));
    }

    public function test_ambiguous_or_invalid_money_is_rejected(): void
    {
        foreach (['12,5', '1,23', 'abc', '1.2.3', '--5', ''] as $bad) {
            try {
                ValueParser::money($bad);
                $this->fail("accepted $bad");
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_dates(): void
    {
        $this->assertSame('2026-03-15', ValueParser::date('2026-03-15'));
        $this->assertSame('2026-03-15', ValueParser::date('2026-03-15 00:00:00'));
        $this->assertSame('2026-03-15', ValueParser::date('15.03.2026'));
        // Excel day numbers (date formatting lost)
        $this->assertSame('2026-10-08', ValueParser::date(46303));
        $this->assertSame('2026-10-08', ValueParser::date(46303.0));
        $this->assertSame('2026-03-15', ValueParser::date(new DateTimeImmutable('2026-03-15 10:00')));
        $this->assertSame('2026-04-03', ValueParser::date('04/03/2026', 'm/d/Y'));
        $this->assertSame('2026-03-04', ValueParser::date('04/03/2026', 'd/m/Y'));
        // Month names (Scale Insights exports 01-Jun-25)
        $this->assertSame('2025-06-01', ValueParser::date('01-Jun-25'));
        $this->assertSame('2026-10-13', ValueParser::date('13-oct-2026'));
        $this->assertSame('2026-09-30', ValueParser::date('30 September 2026'));
        $this->assertSame('2026-09-30', ValueParser::date('Sep 30, 2026'));
        foreach (['04/03/2026', '2026-02-30', '31.13.2026', 'yesterday', '1999-12-31', '31-Feb-25', '01-Foo-25', '01-Junee-25'] as $bad) {
            try {
                ValueParser::date($bad);
                $this->fail("accepted $bad");
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_markets_currencies_integers_asins(): void
    {
        $this->assertSame('DE', ValueParser::market('Germany (EUR)'));
        $this->assertSame('UK', ValueParser::market('gb'));
        $this->assertSame('SE', ValueParser::market('Sweden (SEK)'));
        $this->assertNull(ValueParser::dashboardMarketplace(''));
        $this->assertSame('CA', ValueParser::dashboardMarketplace('ca'));
        $this->assertSame('EUR', ValueParser::currency('eur'));
        $this->assertSame(1234, ValueParser::integer('1,234'));
        $this->assertSame(5, ValueParser::integer(5.0));
        $this->assertSame('B0ABCDEF12', ValueParser::asin(' b0abcdef12 '));
        $this->expectException(InvalidArgumentException::class);
        ValueParser::dashboardMarketplace('DE');
    }

    public function test_csv_writer_neutralises_formulas_but_keeps_numbers(): void
    {
        $this->assertSame("'=1+1", CsvWriter::cell('=1+1'));
        $this->assertSame("'+SUM(A1)", CsvWriter::cell('+SUM(A1)'));
        $this->assertSame("'-2+3", CsvWriter::cell('-2+3'));
        $this->assertSame("'@cmd", CsvWriter::cell('@cmd'));
        $this->assertSame("'\tx", CsvWriter::cell("\tx"));
        $this->assertSame('-12.5', CsvWriter::cell(-12.5));
        $this->assertSame('"a,b ""c"""', CsvWriter::cell('a,b "c"'));
        $this->assertSame('', CsvWriter::cell(null));
    }
}
