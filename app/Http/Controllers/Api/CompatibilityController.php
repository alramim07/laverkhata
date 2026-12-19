<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Contracts\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\DeviceModel;
use App\Models\Owner;
use App\Models\Product;
use App\Models\ProductCompatibility;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CompatibilityController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request);
        TenantContext::set($store);

        $query = ProductCompatibility::query()
            ->with(['product:id,name', 'deviceModel:id,name,device_brand_id', 'deviceModel.brand:id,name'])
            ->orderByDesc('created_at');

        if ($request->filled('product_id')) {
            $query->where('product_id', (string) $request->query('product_id'));
        }
        if ($request->filled('device_model_id')) {
            $query->where('device_model_id', (string) $request->query('device_model_id'));
        }

        $data = $query->get()->map(static fn (ProductCompatibility $row): array => [
            'id' => $row->id,
            'product_id' => $row->product_id,
            'product_name' => $row->product?->name,
            'device_model_id' => $row->device_model_id,
            'device_model_name' => $row->deviceModel?->name,
            'device_brand_name' => $row->deviceModel?->brand?->name,
            'notes' => $row->notes,
        ])->values();

        return response()->json(['data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'product_id' => ['required', 'string'],
            'device_model_id' => ['required', 'string'],
            'product_variant_id' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        /** @var Owner $owner */
        $owner = $request->user();
        if (! $owner instanceof Owner) {
            abort(403);
        }

        $product = Product::query()->where('store_id', $store->id)->findOrFail($validated['product_id']);
        $model = DeviceModel::query()->where('store_id', $store->id)->findOrFail($validated['device_model_id']);

        $compat = ProductCompatibility::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_variant_id' => $validated['product_variant_id'] ?? null,
            'device_model_id' => $model->id,
            'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) : null,
        ]);

        $this->auditLogger->record('compatibility.created', 'product_compatibility', $compat->id, null, [
            'product_id' => $compat->product_id,
            'device_model_id' => $compat->device_model_id,
        ]);

        return response()->json(['data' => ['id' => $compat->id]], 201);
    }

    private function resolveStore(Request $request, ?string $storeId = null): Store
    {
        $storeId = $storeId ?? (string) $request->query('store_id', $request->input('store_id', ''));
        abort_if($storeId === '', 422, 'store_id is required.');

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
