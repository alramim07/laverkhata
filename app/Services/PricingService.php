<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Pricing\Money;
use App\Domain\Pricing\VatMode;
use App\Models\Product;
use InvalidArgumentException;

final class PricingService
{
    public function __construct(private readonly DiscountPolicy $discountPolicy)
    {
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function quote(
        Product $product,
        int $qty,
        string $unitPrice,
        ?string $discount,
        VatMode $mode,
        string $rate,
        string $cost,
        array $options = [],
    ): array {
        if ($qty <= 0) {
            throw new InvalidArgumentException('Quantity must be positive.');
        }

        $gross = Money::round(Money::mul(Money::dec($unitPrice), (string) $qty, 8), 2);
        $net = $this->discountPolicy->apply($gross, $discount, $options['discount_cap_percent'] ?? null);

        $vatAmount = '0.00';
        if (Money::cmp($rate, '0') > 0) {
            $vatAmount = $mode === VatMode::Inclusive
                ? Money::round(Money::sub($net, Money::div($net, Money::add('1', Money::div($rate, '100', 8), 8), 8), 8), 2)
                : Money::round(Money::div(Money::mul($net, $rate, 8), '100', 8), 2);
        }

        $total = $mode === VatMode::Inclusive ? $net : Money::round(Money::add($net, $vatAmount, 8), 2);
        $perUnitNet = Money::round(Money::div($net, (string) $qty, 8), 2);
        $belowCost = Money::cmp($perUnitNet, Money::dec($cost)) < 0;
        $requiresApproval = false;

        if ($belowCost) {
            $actorRole = (string) ($options['actor_role'] ?? 'owner');
            $allow = (bool) ($options['allow_below_cost'] ?? false);
            if ($actorRole !== 'owner' && ! $allow) {
                throw new InvalidArgumentException('Below-cost sale is not allowed.');
            }
            $requiresApproval = $actorRole !== 'owner' && $allow;
        }

        return [
            'gross' => $gross,
            'net' => $net,
            'vat_amount' => $vatAmount,
            'total' => $total,
            'below_cost' => $belowCost,
            'requires_owner_approval' => $requiresApproval,
        ];
    }
}
