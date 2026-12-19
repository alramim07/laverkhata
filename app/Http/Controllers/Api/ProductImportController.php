<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\CreateProduct;
use App\Exports\ProductExport;
use App\Http\Controllers\Controller;
use App\Imports\ProductImport;
use App\Models\Owner;
use App\Models\Product;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Maatwebsite\Excel\Facades\Excel;

final class ProductImportController extends Controller
{
    public function __construct(private readonly CreateProduct $createProduct)
    {
    }

    public function import(Request $request): JsonResponse
    {
        $this->authorize('create', Product::class);

        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        /** @var Owner $owner */
        $owner = $request->user();
        $store = Store::query()->where('owner_id', $owner->id)->findOrFail($validated['store_id']);
        TenantContext::set($store);

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $import = new ProductImport($owner, $store, $this->createProduct, $dryRun);
        Excel::import($import, $request->file('file'));

        return response()->json([
            'created' => $import->created,
            'errors' => $import->errors,
            'dry_run' => $dryRun,
        ]);
    }

    public function export(Request $request)
    {
        $this->authorize('viewAny', Product::class);

        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        $user = $request->user();
        $includeCost = $user instanceof Owner && $user->can('viewCost', Product::class);

        $page = (int) ($validated['page'] ?? 1);
        $export = new ProductExport($store->id, $includeCost, $page);
        $csv = Excel::raw($export, \Maatwebsite\Excel\Excel::CSV);

        return response()->streamDownload(static function () use ($csv): void {
            echo $csv;
        }, 'products-page-'.$page.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function resolveOwnedStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if ($user instanceof Owner) {
            $store = Store::query()->find($storeId);
            if ($store === null || $store->owner_id !== $user->id) {
                abort(403);
            }

            return $store;
        }

        $store = Store::query()->find($storeId);
        if ($store === null || (string) $user?->store_id !== (string) $store->id) {
            abort(403);
        }

        return $store;
    }
}
