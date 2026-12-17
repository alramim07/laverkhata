<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Contracts\StoreProvisioner;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCreateRequest;
use App\Models\Owner;
use Illuminate\Http\JsonResponse;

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
        ], 201);
    }
}
