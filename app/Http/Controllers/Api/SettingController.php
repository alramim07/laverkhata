<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Contracts\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SettingController extends Controller
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $settings = $store->settings_json ?? [];
        $defaults = [
            'vat_rate' => '0.0000',
            'discount_cap_percent' => '10.0000',
            'warranty_months_default' => 0,
            'invoice_prefix' => 'INV',
            'keep_cart' => false,
        ];

        return response()->json(['data' => array_merge($defaults, $settings, ['retail_address' => $store->retail_address, 'email' => $store->email, 'phone' => $store->phone])]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'discount_cap_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'warranty_months_default' => ['nullable', 'integer', 'min:0', 'max:60'],
            'invoice_prefix' => ['nullable', 'string', 'max:10'],
            'keep_cart' => ['nullable', 'boolean'], 'retail_address' => ['sometimes', 'nullable', 'string', 'max:255'], 'email' => ['sometimes', 'nullable', 'email', 'max:255'], 'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);

        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        $settings = $store->settings_json ?? [];
        $before = $settings;

        if (isset($validated['vat_rate'])) {
            $settings['vat_rate'] = (string) $validated['vat_rate'];
        }
        if (isset($validated['discount_cap_percent'])) {
            $settings['discount_cap_percent'] = (string) $validated['discount_cap_percent'];
        }
        if (isset($validated['warranty_months_default'])) {
            $settings['warranty_months_default'] = $validated['warranty_months_default'];
        }
        if (isset($validated['invoice_prefix'])) {
            $settings['invoice_prefix'] = $validated['invoice_prefix'];
        }
        if (isset($validated['keep_cart'])) {
            $settings['keep_cart'] = $validated['keep_cart'];
        }

        $store->settings_json = $settings;
        foreach (['retail_address', 'email', 'phone'] as $key) { if (array_key_exists($key, $validated)) { $v = $validated[$key]; $store->{$key} = ($v === null || trim($v) === '') ? null : trim($v); } }
        $store->save();
        $settings = array_merge($settings, ['retail_address' => $store->retail_address, 'email' => $store->email, 'phone' => $store->phone]);

        $this->audit->record('setting.update', 'store_settings', $store->id, $before, $settings);

        return response()->json(['data' => $settings]);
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

    private function resolveOwnedStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }
        $store = Store::query()->find($storeId);
        if ($store === null || $store->owner_id !== $user->id) {
            abort(403);
        }

        return $store;
    }
}
