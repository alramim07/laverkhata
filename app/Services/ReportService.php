<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Owner;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class ReportService
{
    public const MAX_PER_PAGE = 100;

    /** Invoice statuses excluded from sales/profit reports (same as Sell Report). */
    private const EXCLUDED_INVOICE_STATUSES = ['returned', 'void', 'voided', 'cancelled'];

    public function profitReport(Store $store, int $page = 1, int $perPage = 50): LengthAwarePaginator
    {
        $perPage = min($perPage, self::MAX_PER_PAGE);
        
        return SaleInvoice::query()
            ->where('store_id', $store->id)
            ->whereNotIn('status', self::EXCLUDED_INVOICE_STATUSES)
            ->with(['items.product'])
            ->latest()
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function salesReport(Store $store, int $page = 1, int $perPage = 50): LengthAwarePaginator
    {
        $perPage = min($perPage, self::MAX_PER_PAGE);
        
        return SaleInvoice::query()
            ->where('store_id', $store->id)
            ->whereNotIn('status', self::EXCLUDED_INVOICE_STATUSES)
            ->latest()
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function exportSalesCsv(Store $store): string
    {
        $invoices = SaleInvoice::query()
            ->where('store_id', $store->id)
            ->whereNotIn('status', self::EXCLUDED_INVOICE_STATUSES)
            ->with(['items.product'])
            ->latest()
            ->limit(self::MAX_PER_PAGE)
            ->get();

        $rows = [];
        $rows[] = ['Invoice Number', 'Date', 'Customer', 'Items', 'Net Amount', 'VAT', 'Total'];
        
        foreach ($invoices as $invoice) {
            $items = $invoice->items->map(function ($item) {
                return $item->product?->name . ' x' . $item->quantity . ' @' . $item->unit_price;
            })->implode('; ');

            $rows[] = [
                $this->sanitizeCsvCell($invoice->invoice_number),
                $this->sanitizeCsvCell($invoice->created_at?->format('Y-m-d H:i') ?? ''),
                $this->sanitizeCsvCell(''),
                $this->sanitizeCsvCell($items),
                $this->sanitizeCsvCell((string) $invoice->net_amount),
                $this->sanitizeCsvCell((string) $invoice->vat_amount),
                $this->sanitizeCsvCell((string) $invoice->total_amount),
            ];
        }

        return $this->arrayToCsv($rows);
    }

    private function sanitizeCsvCell(string $value): string
    {
        // Neutralize formula injection: prefix dangerous starters with single quote
        $dangerousPrefixes = ['=', '+', '-', '@', '\t', '\r', '\n'];
        $firstChar = $value[0] ?? '';
        
        if (in_array($firstChar, $dangerousPrefixes, true)) {
            return "'" . $value;
        }
        
        // Also escape embedded quotes and wrap in quotes if contains comma, quote, or newline
        if (str_contains($value, ',') || str_contains($value, '"') || str_contains($value, "\n") || str_contains($value, "\r")) {
            return '"' . str_replace('"', '""', $value) . '"';
        }
        
        return $value;
    }

    private function arrayToCsv(array $rows): string
    {
        $output = '';
        foreach ($rows as $row) {
            $output .= implode(',', $row) . "\n";
        }
        return $output;
    }
}
