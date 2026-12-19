<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Services\InvoiceRenderer;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class InvoicePrintController extends Controller
{
    public function __construct(private readonly InvoiceRenderer $renderer)
    {
    }

    public function show(Request $request, string $invoice): Response
    {
        $format = (string) $request->query('format', 'a4');
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $model = SaleInvoice::query()->findOrFail($invoice);
        if ((string) $model->store_id !== (string) $store->id) {
            abort(404);
        }

        $pdf = $this->renderer->render($model, $store, $format);

        return response($pdf, 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="invoice-'.$model->invoice_number.'.pdf"');
    }

    private function resolveStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if ($storeId === '') {
            abort(422, 'store_id is required.');
        }

        $store = Store::query()->find($storeId);
        if ($store === null) {
            abort(404);
        }
        if ($user instanceof Owner) {
            if ($store->owner_id !== $user->id) {
                abort(403);
            }

            return $store;
        }
        if ((string) $user?->store_id !== (string) $store->id) {
            abort(403);
        }

        return $store;
    }
}
