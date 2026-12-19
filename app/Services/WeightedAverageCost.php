<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\StockBalance;
use InvalidArgumentException;

final class WeightedAverageCost
{
    public function next(StockBalance $balance, int $qty, string $unitCost): string
    {
        if ($qty <= 0) {
            throw new InvalidArgumentException('Quantity must be positive.');
        }

        $oldQty = $this->dec((string) $balance->quantity_on_hand);
        $oldCost = $this->dec((string) $balance->weighted_average_cost);
        $inQty = $this->dec((string) $qty);
        $inCost = $this->dec($unitCost);

        $oldValue = bcmul($oldQty, $oldCost, 8);
        $inValue = bcmul($inQty, $inCost, 8);
        $totalQty = bcadd($oldQty, $inQty, 8);

        if (bccomp($totalQty, '0', 8) <= 0) {
            return '0.0000';
        }

        $avg = bcdiv(bcadd($oldValue, $inValue, 8), $totalQty, 8);

        return $this->round4($avg);
    }

    public function round4(string $value): string
    {
        $v = $this->dec($value);
        $negative = str_starts_with($v, '-');
        $abs = $negative ? substr($v, 1) : $v;
        [$int, $frac] = array_pad(explode('.', $abs, 2), 2, '');
        $frac = str_pad($frac, 5, '0'); // need 5th digit
        $digits = ltrim($int.$frac, '0');
        $digits = $digits === '' ? '0' : $digits;
        // round half up based on 5th decimal
        $scale = 4;
        $factor = bcpow('10', (string) $scale, 0);
        $shifted = bcmul(($negative ? '-' : '').$abs, $factor, 8);
        [$si, $sf] = array_pad(explode('.', $shifted, 2), 2, '');
        $roundUp = ($sf !== '' && ((int) $sf[0]) >= 5);
        $rounded = $roundUp
            ? ($negative ? bcsub($si, '1', 0) : bcadd($si, '1', 0))
            : $si;
        $negOut = str_starts_with($rounded, '-');
        $body = ltrim($negOut ? substr($rounded, 1) : $rounded, '0');
        $body = $body === '' ? '0' : $body;
        $body = str_pad($body, $scale + 1, '0', STR_PAD_LEFT);

        return ($negOut ? '-' : '').substr($body, 0, -$scale).'.'.substr($body, -$scale);
    }

    private function dec(string $value): string
    {
        $v = trim($value);
        if ($v === '' || ! preg_match('/^-?\d+(?:\.\d+)?$/', $v)) {
            throw new InvalidArgumentException('Invalid decimal value.');
        }

        return str_contains($v, '.') ? $v : $v.'.0';
    }
}
