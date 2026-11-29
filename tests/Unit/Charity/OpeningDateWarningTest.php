<?php

declare(strict_types=1);

namespace CharityCashbook\Tests\Unit\Charity;

use CharityCashbook\Charity\OpeningDateWarning;
use PHPUnit\Framework\TestCase;

class OpeningDateWarningTest extends TestCase
{
    public function testZeroOpeningBalanceSuggestsMovingOrClearingTheDate(): void
    {
        $warning = OpeningDateWarning::build(
            ['name' => 'Rent Fund', 'opening_balance' => '0.00', 'opening_balance_date' => '2026-03-30'],
            ['count' => 1, 'net' => '2916.00', 'first_date' => '2026-03-30'],
            '/charity/2/funds/7/edit'
        );

        $this->assertSame(
            'Rent Fund: 1 transaction dated on or before 2026-03-30 (net £2,916.00) is not counted, because it is treated as already included in the opening balance of £0.00 as at 2026-03-30.',
            $warning['summary']
        );
        $this->assertSame(['If they should be counted, clear the opening balance date or change it to 2026-03-29.'], $warning['actions']);
        $this->assertSame('/charity/2/funds/7/edit', $warning['url']);
    }

    public function testNonZeroOpeningBalanceOffersAnEquivalentRestatement(): void
    {
        $warning = OpeningDateWarning::build(
            ['name' => 'Bank', 'opening_balance' => '13358.05', 'opening_balance_date' => '2025-11-12'],
            ['count' => 40, 'net' => '2418.52', 'first_date' => '2025-09-01']
        );

        $this->assertStringContainsString('40 transactions dated on or before 2025-11-12 (net £2,418.52) are not counted, because they are', $warning['summary']);
        // 13,358.05 - 2,418.52: same closing balance, with every transaction counted
        $this->assertStringContainsString('change the opening balance to £10,939.53 as at 2025-08-31', $warning['actions'][0]);
        $this->assertStringContainsString('change only the date to 2025-08-31', $warning['actions'][1]);
    }

    public function testNegativeNetIsShownWithSign(): void
    {
        $warning = OpeningDateWarning::build(
            ['name' => 'Tin', 'opening_balance' => '10.00', 'opening_balance_date' => '2026-01-23'],
            ['count' => 2, 'net' => '-5.50', 'first_date' => '2026-01-01']
        );

        $this->assertStringContainsString('(net -£5.50)', $warning['summary']);
        $this->assertStringContainsString('change the opening balance to £15.50 as at 2025-12-31', $warning['actions'][0]);
        $this->assertStringContainsString($warning['summary'], OpeningDateWarning::asText($warning));
    }
}
