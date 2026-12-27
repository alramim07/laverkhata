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
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Request;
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

        // A 4-6 digit PIN is brute-forceable: lock till switching for
        // this store+IP after 5 wrong PINs in 15 minutes, and audit it.
        $keys = [
            'till-pin:store:'.$store->id,
            'till-pin:ip:'.Request::ip(),
        ];
        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, 5)) {
                $this->auditLogger->record('till.pin_locked', 'store', $store->id, null, ['ip' => Request::ip()]);
                throw new ThrottleRequestsException('Too many PIN attempts. Try again later.');
            }
        }

        $matches = Manager::query()
            ->where('store_id', $store->id)
            ->where('status', 'active')
            ->whereNotNull('pin_hash')
            ->get()
            ->filter(static fn (Manager $candidate): bool => Hash::check($pin, (string) $candidate->pin_hash));

        // Duplicate PINs (legacy data) must not silently pick the first
        // manager: sales would be attributed to the wrong person.
        $manager = $matches->count() === 1 ? $matches->first() : null;

        if ($manager === null) {
            foreach ($keys as $key) {
                RateLimiter::hit($key, 900);
            }
            $this->auditLogger->record('till.pin_failed', 'store', $store->id, null, [
                'ip' => Request::ip(),
                'ambiguous' => $matches->count() > 1,
            ]);
            throw ValidationException::withMessages(['pin' => 'The PIN is invalid for this store.']);
        }

        foreach ($keys as $key) {
            RateLimiter::clear($key);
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
