<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\StockBalance;
use App\Models\StockLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileStock extends Command
{
    protected $signature = 'stock:reconcile {--store_id=}';

    protected $description = 'Recompute stock balances from the append-only stock ledger and report mismatches.';

    public function handle(): int
    {
        $query = StockLedger::query()
            ->select('store_id', 'owner_id', 'product_id', 'product_variant_id', DB::raw("SUM(quantity_delta) as qty"))
            ->groupBy('store_id', 'owner_id', 'product_id', 'product_variant_id');

        if ($this->option('store_id')) {
            $query->where('store_id', (string) $this->option('store_id'));
        }

        $rows = $query->get();
        $mismatches = 0;

        foreach ($rows as $row) {
            $balance = StockBalance::query()
                ->where('store_id', $row->store_id)
                ->where('product_id', $row->product_id)
                ->where('product_variant_id', $row->product_variant_id)
                ->first();

            $ledgerQty = number_format((float) $row->qty, 4, '.', '');
            $balanceQty = $balance ? number_format((float) $balance->quantity_on_hand, 4, '.', '') : '0.0000';

            if ($ledgerQty !== $balanceQty) {
                $mismatches++;
                $this->warn("Mismatch store={$row->store_id} product={$row->product_id} ledger={$ledgerQty} balance={$balanceQty}");
                if ($balance) {
                    $balance->quantity_on_hand = $ledgerQty;
                    $balance->save();
                }
            }
        }

        $this->info("Reconciled {$rows->count()} balance keys. Mismatches: {$mismatches}.");

        return self::SUCCESS;
    }
}
