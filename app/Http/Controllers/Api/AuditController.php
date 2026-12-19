<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Contracts\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AuditController extends Controller
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $store = $this->resolveOwnedStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $logs = AuditLog::query()
            ->where('store_id', $store->id)
            ->latest()
            ->paginate(50);

        return response()->json(['data' => $logs->items()]);
    }

    private function resolveOwnedStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }
        if ($storeId === '') {
            abort(422, 'store_id is required.');
        }

        $store = Store::query()->find($storeId);
        if ($store === null || $store->owner_id !== $user->id) {
            abort(403);
        }

        return $store;
    }
}
