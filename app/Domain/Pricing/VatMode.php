<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

enum VatMode: string
{
    case Inclusive = 'inclusive';
    case Exclusive = 'exclusive';
}
