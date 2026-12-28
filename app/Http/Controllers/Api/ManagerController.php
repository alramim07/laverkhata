<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\CreateManager;
use App\Contracts\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\ManagerCreateRequest;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Models\TillSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ManagerController extends Controller
{
    public function __construct(
        private readonly CreateManager $createManager,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $managers = Manager::query()
            ->where(function ($query) use ($owner): void {
                $query->where('owner_id', $owner->id)
                    ->orWhereHas('store', fn ($store) => $store->where('owner_id', $owner->id));
            })
            ->with('store:id,name')
            ->orderBy('name')
            ->get()
            ->map(fn (Manager $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'username' => $m->username,
                'email' => $m->email,
                'storeId' => $m->store_id,
                'storeName' => $m->store?->name ?? 'Main Store',
            ]);

        return response()->json($managers);
    }

    public function store(ManagerCreateRequest $request): JsonResponse
    {
        $this->authorize('manage', Manager::class);

        /** @var Owner $owner */
        $owner = $request->user();
        $store = Store::query()->findOrFail($request->string('store_id')->toString());

        try {
            $result = $this->createManager->execute(
                $owner,
                $store,
                $request->string('name')->toString(),
                $request->string('email')->toString(),
                $request->string('username')->toString(),
                $request->input('password'),
                $request->input('pin'),
            );
        } catch (InvalidArgumentException $e) {
            // Weak/duplicate PIN, malformed PIN, or an email/username that
            // is already in use: a client error, not a 500.
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $manager = $result['manager'];

        return response()->json([
            'id' => $manager->id,
            'owner_id' => $manager->owner_id,
            'store_id' => $manager->store_id,
            'name' => $manager->name,
            'email' => $manager->email,
            'username' => $manager->username,
            'temporary_password' => $result['password'],
            'pin' => $result['pin'],
        ], 201);
    }

    public function destroy(Manager $manager): JsonResponse
    {
        $this->authorize('delete', $manager);

        DB::transaction(function () use ($manager): void {
            TillSession::query()
                ->where('user_type', $manager::class)
                ->where('user_id', $manager->id)
                ->whereNull('ended_at')
                ->update(['ended_at' => now()]);

            $this->auditLogger->record('manager.removed', 'manager', $manager->id, null, [
                'owner_id' => $manager->owner_id,
                'store_id' => $manager->store_id,
                'username' => $manager->username,
            ]);

            $manager->delete();
        });

        return response()->json(['message' => 'Manager removed.']);
    }
}
