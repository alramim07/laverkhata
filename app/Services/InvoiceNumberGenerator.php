<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Store;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class InvoiceNumberGenerator
{
    /**
     * Global sequence across ALL sale_invoices (every store/owner), so
     * the public SMS link domain/INV-000001 can never collide between
     * stores. Format stays INV-000001. Existing per-store duplicates
     * keep working (latest match wins in publicShow); new numbers are
     * always above the current global max, so they are unique.
     * Note: no global unique index on invoice_number — adding one
     * would fail migration while legacy duplicates exist. The
     * composite unique (store_id, invoice_number) stays as backstop.
     */
    public function next(Store $store): string
    {
        return DB::transaction(function () use ($store): string {
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->first();
            if ($locked === null) {
                throw new RuntimeException('Store not found.');
            }

            $last = DB::table('sale_invoices')->max('invoice_number');
            $num = 1;
            if (is_string($last) && preg_match('/^INV-(\d+)$/', $last, $m) === 1) {
                $num = ((int) $m[1]) + 1;
            }

            return 'INV-'.str_pad((string) $num, 6, '0', STR_PAD_LEFT);
        });
    }
}
