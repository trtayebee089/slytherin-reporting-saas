<?php

namespace Tests\Unit;

use App\Support\Ask\QuestionParser;
use PHPUnit\Framework\TestCase;

class QuestionParserTest extends TestCase
{
    private const ANCHOR = '2026-10-21';

    private function parse(string $q, array $mps = ['US', 'UK', 'CA']): array
    {
        $p = QuestionParser::parse($q, self::ANCHOR, $mps);
        $p['range'] = $p['range']?->toArray();

        return $p;
    }

    public function test_metrics_are_matched_most_specific_first(): void
    {
        $this->assertSame(['ppcSpend', 'acos'], $this->parse('What was ad spend and ACOS?')['metrics']);
        $this->assertSame(['ppcSales', 'organicSales'], $this->parse('ppc sales vs organic sales')['metrics']);
        $this->assertSame(['tacos', 'sales'], $this->parse('How did sales and TACoS change?')['metrics']);
        $this->assertSame(['margin', 'contribution'], $this->parse('profit and margin')['metrics']);
        $this->assertSame(QuestionParser::PPC_SET, $this->parse('How is PPC doing?')['metrics']);
        $this->assertSame([], $this->parse('How are we doing?')['metrics']);
    }

    public function test_marketplaces_need_capital_codes_or_names(): void
    {
        $this->assertSame(['US'], $this->parse('Sales in the US')['marketplaces']);
        $this->assertSame([], $this->parse('tell us about sales')['marketplaces']);
        $this->assertSame(['UK', 'CA'], $this->parse('sales in uk and Canada')['marketplaces']);
        // A marketplace the client does not sell in is ignored
        $this->assertSame([], $this->parse('sales in Australia')['marketplaces']);
    }

    public function test_breakdowns(): void
    {
        $this->assertSame('marketplace', $this->parse('TACoS by marketplace')['breakdown']);
        $this->assertSame('marketplace', $this->parse('compare UK and CA sales')['breakdown']);
        $this->assertSame('day', $this->parse('show daily sales')['breakdown']);
        $this->assertNull($this->parse('sales this month vs last month')['breakdown']);
    }

    public function test_date_ranges_are_relative_to_the_anchor(): void
    {
        $this->assertSame(['from' => '2026-09-22', 'to' => '2026-10-21'], $this->parse('sales last 30 days')['range']);
        $this->assertSame(['from' => '2026-10-01', 'to' => '2026-10-21'], $this->parse('sales this month')['range']);
        $this->assertSame(['from' => '2026-09-01', 'to' => '2026-09-30'], $this->parse('profit last month')['range']);
        $this->assertSame(['from' => '2026-09-01', 'to' => '2026-09-30'], $this->parse('sales in September')['range']);
        // A month after the anchor means last year's
        $this->assertSame(['from' => '2025-12-01', 'to' => '2025-12-31'], $this->parse('sales in December')['range']);
        $this->assertSame(['from' => '2026-07-01', 'to' => '2026-09-30'], $this->parse('ACOS in Q3')['range']);
        $this->assertSame(['from' => '2026-09-01', 'to' => '2026-09-14'], $this->parse('sales 2026-09-14 to 2026-09-01')['range']);
        $this->assertSame(['from' => self::ANCHOR, 'to' => self::ANCHOR], $this->parse('sales yesterday')['range']);
        // Words that contain month abbreviations are not months
        $this->assertNull($this->parse('margin by market')['range']);
        $this->assertNull($this->parse('did sales decrease?')['range']);
    }
}
