<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Store;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class InvoiceNumberGenerator
{
    public function next(Store $store): string
    {
        return DB::transaction(function () use ($store): string {
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->first();
            if ($locked === null) {
                throw new RuntimeException('Store not found.');
            }

            $last = DB::table('sale_invoices')->where('store_id', $store->id)->max('invoice_number');
            $num = 1;
            if (is_string($last) && preg_match('/^INV-(\d+)$/', $last, $m) === 1) {
                $num = ((int) $m[1]) + 1;
            }

            return 'INV-'.str_pad((string) $num, 6, '0', STR_PAD_LEFT);
        });
    }
}
