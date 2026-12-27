<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        // Audience lives in meta_json: owner notifications (invoice
        // returns) vs manager notifications (purchase approve/reject).
        // Legacy rows without an audience stay visible to both.
        $audience = $request->user() instanceof Owner ? 'owner' : 'manager';
        $notifications = Notification::query()
            ->where('store_id', $store->id)
            ->where(function ($q) use ($audience): void {
                $q->whereNull('meta_json->audience')
                    ->orWhere('meta_json->audience', $audience)
                    ->orWhere('meta_json->audience', 'both');
            })
            ->latest()
            ->paginate(50); 

        return response()->json(['data' => $notifications->items()]);
    }

    public function markAsRead(Request $request, string $notification): JsonResponse
    {
        $store = $this->resolveOwnedStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $model = Notification::query()->findOrFail($notification);
        if ((string) $model->store_id !== (string) $store->id) {
            abort(404);
        }

        $model->read_at = now();
        $model->save();

        return response()->json(['data' => ['id' => $model->id, 'read_at' => $model->read_at?->toIso8601String()]]);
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
