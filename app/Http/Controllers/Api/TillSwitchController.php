<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\SwitchTillUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\TillSwitchRequest;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Http\JsonResponse;

final class TillSwitchController extends Controller
{
    public function __construct(private readonly SwitchTillUser $switch)
    {
    }

    public function switch(TillSwitchRequest $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();
        $store = Store::query()->findOrFail($request->string('store_id')->toString());

        $session = $this->switch->execute($owner, $store, $request->string('pin')->toString());

        return response()->json([
            'id' => $session->id,
            'owner_id' => $session->owner_id,
            'store_id' => $session->store_id,
            'user_type' => $session->user_type,
            'user_id' => $session->user_id,
            'cart_json' => $session->cart_json,
            'started_at' => $session->started_at?->toJSON(),
        ]);
    }
}
