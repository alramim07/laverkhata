<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Contracts\StoreProvisioner;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCreateRequest;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StoreController extends Controller
{
    public function __construct(private readonly StoreProvisioner $provisioner)
    {
    }

    public function store(StoreCreateRequest $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $store = $this->provisioner->create(
            $owner,
            $request->string('name')->toString(),
            $request->input('slug'),
        );

        return response()->json([
            'id' => $store->id,
            'owner_id' => $store->owner_id,
            'name' => $store->name,
            'slug' => $store->slug,
            'status' => $store->status,
            'retail_address' => $store->retail_address,
            'email' => $store->email,
            'phone' => $store->phone,
        ], 201);
    }

    /** Update a store's retail info shown on invoices (owner only). */
    public function update(Request $request, string $storeId): JsonResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof Owner, 403);

        $validated = $request->validate([
            'retail_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[+0-9][0-9\s\-()]*$/'],
        ]);

        $store = Store::query()->where('owner_id', $owner->id)->find($storeId);
        abort_if($store === null, 404);

        foreach (['retail_address', 'email', 'phone'] as $key) {
            if (array_key_exists($key, $validated)) {
                $value = $validated[$key];
                $store->{$key} = ($value === null || trim($value) === '') ? null : trim($value);
            }
        }
        $store->save();

        return response()->json(['data' => [
            'id' => $store->id,
            'name' => $store->name,
            'slug' => $store->slug,
            'status' => $store->status,
            'retail_address' => $store->retail_address,
            'email' => $store->email,
            'phone' => $store->phone,
        ]]);
    }
}
