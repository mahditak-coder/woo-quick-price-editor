<?php
declare(strict_types=1);

namespace WCQPE\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCQPE\Pricing;

final class RoundingTest extends TestCase
{
    public function testRoundingNamesAreStable(): void
    {
        $this->assertSame(['none', 'nearest_1000', 'nearest_5000', 'nearest_10000', 'nearest_100000', 'end_999', 'end_9', 'end_90'], Pricing::ROUNDINGS);
        $none = Pricing::normalizeRule(['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => 10]);
        $this->assertTrue($none['ok']);
        $this->assertSame('none', $none['rule']['rounding']);
        $bad = Pricing::normalizeRule(['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => 10, 'rounding' => 'magic']);
        $this->assertFalse($bad['ok']);
    }

    public function testApplyRoundingValues(): void
    {
        $this->assertSame(12000.0, Pricing::applyRounding(12345.0, 'nearest_1000'));
        $this->assertSame(10000.0, Pricing::applyRounding(12345.0, 'nearest_5000'));
        $this->assertSame(100000.0, Pricing::applyRounding(12345.0, 'nearest_100000'));
        $this->assertSame(12999.0, Pricing::applyRounding(12345.0, 'end_999'));
        $this->assertSame(999.0, Pricing::applyRounding(120.0, 'end_999'));
        $this->assertSame(12349.0, Pricing::applyRounding(12345.0, 'end_9'));
        $this->assertSame(12390.0, Pricing::applyRounding(12345.0, 'end_90'));
        $this->assertSame(12345.0, Pricing::applyRounding(12345.0, 'none'));
    }

    public function testComputeUsesRounding(): void
    {
        $snapshot = ['regular_price' => '100000', 'sale_price' => '', 'sale_from' => '', 'sale_to' => ''];
        $result = Pricing::computeForSnapshot($snapshot, ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => 12.5, 'rounding' => 'nearest_1000'], 2);
        $this->assertTrue($result['ok']);
        $this->assertSame('113000.00', $result['to']);
        $set = Pricing::computeForSnapshot($snapshot, ['field' => 'regular_price', 'mode' => 'set', 'amount' => '12345', 'rounding' => 'end_999'], 0);
        $this->assertTrue($set['ok']);
        $this->assertSame('12999', $set['to']);
        $summary = Pricing::ruleSummary(['field' => 'regular_price', 'mode' => 'set', 'amount' => 5000, 'rounding' => 'end_9']);
        $this->assertStringContainsString('رند کردن', $summary);
        $hashA = Pricing::ruleHash(['field' => 'regular_price', 'mode' => 'set', 'amount' => '10', 'rounding' => 'end_9']);
        $hashB = Pricing::ruleHash(['field' => 'regular_price', 'mode' => 'set', 'amount' => 10, 'rounding' => 'none']);
        $this->assertNotSame($hashA, $hashB);
    }
}
