<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Pricing\Money;
use InvalidArgumentException;

final class DiscountPolicy
{
    public function apply(string $gross, ?string $discount, ?string $capPercent = null): string
    {
        $gross = Money::dec($gross);
        $discount = Money::dec($discount ?? '0');

        if (Money::cmp($discount, '0') < 0) {
            throw new InvalidArgumentException('Discount cannot be negative.');
        }
        if ($capPercent !== null && Money::cmp($discount, $capPercent) > 0) {
            throw new InvalidArgumentException('Discount exceeds configured cap.');
        }
        if (Money::cmp($discount, $gross) > 0) {
            throw new InvalidArgumentException('Discount cannot exceed gross amount.');
        }

        return Money::round(Money::sub($gross, $discount, 8), 2);
    }
}
