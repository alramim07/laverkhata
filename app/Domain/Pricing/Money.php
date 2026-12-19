<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use InvalidArgumentException;

final class Money
{
    public static function dec(string $value): string
    {
        $v = trim($value);
        if ($v === '' || ! preg_match('/^-?\d+(?:\.\d+)?$/', $v)) {
            throw new InvalidArgumentException('Invalid decimal value.');
        }

        return str_contains($v, '.') ? $v : $v.'.0';
    }

    public static function add(string $a, string $b, int $scale = 6): string
    {
        return bcadd(self::dec($a), self::dec($b), $scale);
    }

    public static function sub(string $a, string $b, int $scale = 6): string
    {
        return bcsub(self::dec($a), self::dec($b), $scale);
    }

    public static function mul(string $a, string $b, int $scale = 6): string
    {
        return bcmul(self::dec($a), self::dec($b), $scale);
    }

    public static function div(string $a, string $b, int $scale = 6): string
    {
        $b = self::dec($b);
        if (bccomp($b, '0', $scale) === 0) {
            throw new InvalidArgumentException('Division by zero.');
        }

        return bcdiv(self::dec($a), $b, $scale);
    }

    public static function cmp(string $a, string $b, int $scale = 6): int
    {
        return bccomp(self::dec($a), self::dec($b), $scale);
    }

    public static function round(string $value, int $scale = 2): string
    {
        $v = self::dec($value);
        $negative = str_starts_with($v, '-');
        $abs = $negative ? substr($v, 1) : $v;
        $factor = bcpow('10', (string) $scale, 0);
        $shifted = bcmul($abs, $factor, $scale + 6);
        [$si, $sf] = array_pad(explode('.', $shifted, 2), 2, '');
        $roundUp = $sf !== '' && ((int) $sf[0]) >= 5;
        $rounded = $roundUp ? bcadd($si === '' ? '0' : $si, '1', 0) : ($si === '' ? '0' : $si);
        if ($negative && $roundUp) {
            $rounded = '-'.$rounded;
        } elseif ($negative) {
            $rounded = '-'.$rounded;
        }

        $negOut = str_starts_with($rounded, '-');
        $body = ltrim($negOut ? substr($rounded, 1) : $rounded, '0');
        $body = $body === '' ? '0' : $body;
        $body = str_pad($body, $scale + 1, '0', STR_PAD_LEFT);

        return ($negOut ? '-' : '').substr($body, 0, -$scale).'.'.substr($body, -$scale);
    }
}
