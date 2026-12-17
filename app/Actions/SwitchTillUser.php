<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Models\TillSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class SwitchTillUser
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    public function execute(Owner $owner, Store $store, string $pin): TillSession
    {
        if ($store->owner_id !== $owner->id) {
            throw new AuthorizationException('This store does not belong to the owner.');
        }

        $manager = Manager::query()
            ->where('store_id', $store->id)
            ->where('status', 'active')
            ->get()
            ->first(static fn (Manager $candidate): bool => $candidate->pin_hash !== null
                && Hash::check($pin, $candidate->pin_hash));

        if ($manager === null) {
            throw ValidationException::withMessages(['pin' => 'The PIN is invalid for this store.']);
        }

        return DB::transaction(function () use ($owner, $store, $manager): TillSession {
            $current = TillSession::query()
                ->where('store_id', $store->id)
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->first();

            $settings = $store->settings_json ?? [];
            $cart = ($settings['keep_cart'] ?? false) === true ? ($current?->cart_json ?? []) : [];

            if ($current !== null) {
                $current->ended_at = now();
                $current->save();

                $previousUser = $current->user ?? $owner;
                if ($previousUser instanceof Authenticatable) {
                    $this->recordAs($previousUser, 'till.session_ended', 'till_session', $current->id, [
                        'store_id' => $store->id,
                        'user_id' => $previousUser->getAuthIdentifier(),
                    ]);
                }
            }

            $session = TillSession::query()->create([
                'owner_id' => $owner->id,
                'store_id' => $store->id,
                'user_type' => $manager::class,
                'user_id' => $manager->id,
                'cart_json' => $cart,
                'started_at' => now(),
            ]);

            $this->recordAs($manager, 'till.session_started', 'till_session', $session->id, [
                'store_id' => $store->id,
                'manager_id' => $manager->id,
            ]);

            return $session;
        });
    }

    /**
     * @param array<string, mixed>|null $after
     */
    private function recordAs(
        Authenticatable $user,
        string $action,
        string $entityType,
        string $entityId,
        ?array $after,
    ): void {
        $guard = Auth::guard('sanctum');
        $previous = $guard->user();
        $guard->setUser($user);

        try {
            $this->auditLogger->record($action, $entityType, $entityId, null, $after);
        } finally {
            if ($previous !== null) {
                $guard->setUser($previous);
            } else {
                $guard->forgetUser();
            }
        }
    }
}
