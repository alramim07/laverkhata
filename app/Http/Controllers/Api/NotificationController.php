<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NotificationController extends Controller
{
    /**
     * Notification types that belong to one audience even on legacy rows
     * whose meta_json has no audience recorded.
     *
     * @var array<string,string>
     */
    private const TYPE_AUDIENCE = [
        'purchase_pending' => 'owner',
        'purchase_approved' => 'manager',
        'purchase_rejected' => 'manager',
        // Owner alerts are created without an audience in meta_json;
        // without these entries legacy rows would leak to managers.
        'cash_difference_alert' => 'owner',
        'below_cost_sale' => 'owner',
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            abort(403);
        }

        $storeParam = trim((string) $request->query('store_id', ''));

        if ($user instanceof Owner) {
            // Super Admin is cross-store: with no store_id they must see
            // owner notifications from ALL of their stores. The old code
            // required one store_id (422 without it) and TenantScope then
            // pinned the query to that single store, so a manager purchase
            // request from any other store never reached the owner.
            // Bypass the single-store TenantScope here; owner_id is the
            // security boundary, and an optional store_id (id or slug)
            // only narrows the list to one of the owner's own stores.
            $query = Notification::query()
                ->withoutGlobalScope(TenantScope::class)
                ->where('owner_id', $user->id);

            if ($storeParam !== '') {
                $store = $this->resolveOwnerStore($user, $storeParam);
                $query->where('store_id', $store->id);
            }

            $audience = 'owner';
        } else {
            // Manager: always forced to their own store, whatever
            // store_id they send, and only manager-audience rows.
            if (empty($user->store_id)) {
                abort(403);
            }
            $store = Store::query()->find($user->store_id);
            if ($store === null) {
                abort(403);
            }
            TenantContext::set($store);

            $query = Notification::query()
                ->where('owner_id', $store->owner_id)
                ->where('store_id', $store->id);

            $audience = 'manager';
        }

        // Filter audience in PHP from the cast meta_json instead of a
        // JSON-selector WHERE, so the result cannot depend on how the
        // database (MySQL/MariaDB/SQLite) compares extracted JSON strings.
        $notifications = $query->latest()->limit(500)->get()
            ->filter(fn (Notification $n): bool => $this->visibleTo($n, $audience))
            ->take(50)
            ->values();

        $storeNames = Store::query()
            ->whereIn('id', $notifications->pluck('store_id')->unique()->all())
            ->pluck('name', 'id');

        return response()->json([
            'data' => $notifications->map(fn (Notification $n): array => [
                'id' => $n->id,
                'owner_id' => $n->owner_id,
                'store_id' => $n->store_id,
                // Real store name (e.g. "Main Store"), never the slug.
                'store_name' => $storeNames[$n->store_id] ?? null,
                'type' => $n->type,
                'message' => $n->message,
                'meta_json' => $n->meta_json,
                'read_at' => $n->read_at?->toIso8601String(),
                'created_at' => $n->created_at?->toIso8601String(),
                'updated_at' => $n->updated_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    public function markAsRead(Request $request, string $notification): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            abort(403);
        }

        // No single-store TenantContext for the cross-store owner, so
        // load without the scope and enforce ownership/audience here.
        // store_id is optional (the owner bell has no store context);
        // when sent it may be the store id or slug and must match.
        $model = Notification::query()
            ->withoutGlobalScope(TenantScope::class)
            ->findOrFail($notification);

        if ($user instanceof Owner) {
            if ((string) $model->owner_id !== (string) $user->id || ! $this->visibleTo($model, 'owner')) {
                abort(404);
            }
        } else {
            // Manager: only manager-audience rows of their own store
            // under that store's owner, whatever store_id they send.
            $store = empty($user->store_id) ? null : Store::query()->find($user->store_id);
            if ($store === null
                || (string) $model->store_id !== (string) $store->id
                || (string) $model->owner_id !== (string) $store->owner_id
                || ! $this->visibleTo($model, 'manager')) {
                abort(404);
            }
        }

        $storeParam = trim((string) $request->query('store_id', $request->input('store_id', '')));
        if ($storeParam !== '' && $storeParam !== (string) $model->store_id) {
            $slug = Store::query()->whereKey($model->store_id)->value('slug');
            if ($storeParam !== (string) $slug) {
                abort(404);
            }
        }

        $model->read_at = now();
        $model->save();

        return response()->json(['data' => ['id' => $model->id, 'read_at' => $model->read_at?->toIso8601String()]]);
    }

    /**
     * Mark every unread notification visible to the caller as read.
     * Same scoping as index(): the owner covers owner-audience rows
     * across all their stores (optional store_id narrows to one of
     * their own stores); a manager is forced to manager-audience rows
     * of their own store. Audience is filtered in PHP like index(),
     * so legacy rows without meta audience cannot leak across.
     */
    public function markAllAsRead(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            abort(403);
        }

        $storeParam = trim((string) $request->query('store_id', $request->input('store_id', '')));

        if ($user instanceof Owner) {
            $query = Notification::query()
                ->withoutGlobalScope(TenantScope::class)
                ->where('owner_id', $user->id)
                ->whereNull('read_at');

            if ($storeParam !== '') {
                $store = $this->resolveOwnerStore($user, $storeParam);
                $query->where('store_id', $store->id);
            }

            $audience = 'owner';
        } else {
            if (empty($user->store_id)) {
                abort(403);
            }
            $store = Store::query()->find($user->store_id);
            if ($store === null) {
                abort(403);
            }
            TenantContext::set($store);

            $query = Notification::query()
                ->where('owner_id', $store->owner_id)
                ->where('store_id', $store->id)
                ->whereNull('read_at');

            $audience = 'manager';
        }

        $ids = $query->get()
            ->filter(fn (Notification $n): bool => $this->visibleTo($n, $audience))
            ->pluck('id')
            ->all();

        $updated = $ids === [] ? 0 : Notification::query()
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('id', $ids)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['data' => ['updated' => $updated]]);
    }

    private function visibleTo(Notification $notification, string $audience): bool
    {
        $metaAudience = $notification->meta_json['audience'] ?? null;
        if (is_string($metaAudience) && $metaAudience !== '') {
            return $metaAudience === $audience || $metaAudience === 'both';
        }

        // Legacy row without an audience: known types still go only to
        // their own audience; anything else stays visible to both.
        $typeAudience = self::TYPE_AUDIENCE[$notification->type] ?? null;

        return $typeAudience === null || $typeAudience === $audience;
    }

    private function resolveOwnerStore(Owner $owner, string $storeParam): Store
    {
        // Accept the store id or its slug, but only among this owner's
        // stores, so a tampered value can never read another tenant.
        $store = Store::query()
            ->where('owner_id', $owner->id)
            ->where(fn ($q) => $q->where('id', $storeParam)->orWhere('slug', $storeParam))
            ->first();
        if ($store === null) {
            abort(404);
        }

        return $store;
    }
}
