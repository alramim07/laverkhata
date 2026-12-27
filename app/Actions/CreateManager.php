<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CreateManager
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    /**
     * @return array{manager: Manager, password: string, pin: ?string}
     */
    public function execute(
        Owner $owner,
        Store $store,
        string $name,
        string $email,
        string $username,
        ?string $password = null,
        ?string $pin = null,
    ): array {
        if ($store->owner_id !== $owner->id) {
            throw new AuthorizationException('This store does not belong to the owner.');
        }

        $email = strtolower(trim($email));
        $username = strtolower(trim($username));

        // Manager login looks up email OR username across the whole
        // system, so both must be globally unique and must not collide
        // with each other or with an owner email. Otherwise two people
        // share one login identity and sales can be attributed to the
        // wrong manager/store.
        $identityTaken = Manager::query()
            ->where(fn ($q) => $q->where('email', $email)->orWhere('username', $email)
                ->orWhere('email', $username)->orWhere('username', $username))
            ->exists()
            || Owner::query()->where('email', $email)->orWhere('email', $username)->exists();
        if ($identityTaken) {
            throw new InvalidArgumentException('This manager email or username is already in use. Please choose a different one.');
        }

        if ($pin !== null && ! preg_match('/^\d{4,6}$/', $pin)) {
            throw new InvalidArgumentException('The PIN must be 4 to 6 digits.');
        }

        if ($pin !== null) {
            // Reject guessable PINs and PINs already used in this store:
            // the till identifies a manager by PIN alone, so a shared
            // PIN makes sales attribution (and fraud checks) ambiguous.
            $weak = preg_match('/^(\d)\1+$/', $pin) === 1
                || in_array($pin, ['1234', '12345', '123456', '654321', '012345', '121212', '112233'], true);
            if ($weak) {
                throw new InvalidArgumentException('This PIN is too easy to guess. Please choose a different PIN.');
            }
            $pinTaken = Manager::query()
                ->where('store_id', $store->id)
                ->whereNotNull('pin_hash')
                ->get()
                ->contains(static fn (Manager $m): bool => Hash::check($pin, (string) $m->pin_hash));
            if ($pinTaken) {
                throw new InvalidArgumentException('This PIN is already used by another manager in this store.');
            }
        } 


        $password ??= Str::password(16);

        $manager = Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => $name,
            'email' => $email,
            'username' => $username,
            'password_hash' => Hash::make($password),
            'pin_hash' => $pin === null ? null : Hash::make($pin),
            // Manager credentials are set by the Super Admin; only the owner
            // (Super Admin) account uses temporary credentials.
            'must_change_password' => false,
            'status' => 'active',
        ]);

        $this->auditLogger->record(
            'manager.created',
            'manager',
            $manager->id,
            null,
            [
                'owner_id' => $owner->id,
                'store_id' => $store->id,
                'username' => $username,
                'has_pin' => $pin !== null,
            ],
        );

        return ['manager' => $manager, 'password' => $password, 'pin' => $pin];
    }
}
