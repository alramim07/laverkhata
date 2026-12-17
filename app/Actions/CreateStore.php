<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Contracts\StoreProvisioner;
use App\Exceptions\StoreLimitReachedException;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CreateStore implements StoreProvisioner
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    public function create(Owner $owner, string $name, ?string $slug): Store
    {
        return DB::transaction(function () use ($owner, $name, $slug): Store {
            $locked = Owner::query()->whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $normalizedSlug = $this->normalizeSlug($slug ?? $name, $locked->id);

            $existing = Store::query()
                ->where('owner_id', $locked->id)
                ->where('slug', $normalizedSlug)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            if ($locked->store_count >= $locked->store_limit) {
                throw new StoreLimitReachedException($locked->store_count, $locked->store_limit);
            }

            $store = Store::query()->create([
                'owner_id' => $locked->id,
                'name' => $name,
                'slug' => $normalizedSlug,
                'status' => 'active',
            ]);

            $locked->increment('store_count');

            $this->auditLogger->record(
                'store.created',
                'store',
                $store->id,
                null,
                [
                    'owner_id' => $locked->id,
                    'store_id' => $store->id,
                    'name' => $name,
                    'slug' => $normalizedSlug,
                    'store_count' => $locked->store_count,
                ],
            );

            return $store;
        });
    }

    private function normalizeSlug(string $raw, string $ownerId): string
    {
        $slug = Str::slug($raw);

        if ($slug === '') {
            $slug = substr(hash('sha256', mb_strtolower(trim($raw)).$ownerId), 0, 12);
        }

        return substr($slug, 0, 63);
    }
}
