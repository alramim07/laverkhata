<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Brands become shared owner-wide (same sharing model as suppliers):
 * one brand row per owner + name, usable in every store of that owner.
 *
 * Up:
 *  - backfills brands.owner_id from the brand's store,
 *  - merges duplicate brands of the same owner whose names match after
 *    trimming, collapsing inner whitespace and lower-casing: products
 *    (including soft-deleted ones) and brand_id values inside
 *    items_json / meta_json payloads are repointed to the keeper row,
 *    then the duplicate rows are deleted,
 *  - drops brands.store_id with its foreign key and indexes, and adds
 *    unique(owner_id, name). Case-insensitivity is enforced in the
 *    application logic (and by MySQL's default ci collation).
 *
 * Keeper choice per duplicate group: an active row beats a removed
 * (soft-deleted) row, then the earliest created_at, then the lowest id.
 * The keeper keeps its own name casing.
 *
 * Down is lossy by necessity: merged duplicates cannot be un-merged,
 * so every brand is assigned to its owner's earliest store (brands
 * whose owner has no store keep a null store_id, which is why the
 * restored column stays nullable).
 */
return new class extends Migration
{
    /** Tables whose JSON payloads may carry a brand_id per item. */
    private array $jsonColumns = [
        'purchases' => 'items_json',
        'owner_purchases' => 'items_json',
        'owner_distributions' => 'items_json',
        'notifications' => 'meta_json',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('brands')) {
            return;
        }

        DB::transaction(function (): void {
            if (Schema::hasColumn('brands', 'store_id')) {
                $this->backfillOwnerFromStore();
            }
            $this->mergeDuplicateBrands();
        });

        // Replacement index FIRST. In the original schema the only
        // indexes are unique(store_id, name) and index(owner_id,
        // store_id), and MariaDB/MySQL uses each as the FK index for
        // its leading column: unique(store_id, name) for the store_id
        // FK, index(owner_id, store_id) for the owner_id FK. Dropping
        // either while its FK still depends on it fails with error
        // 1553. A plain index(owner_id) gives the owner_id FK a
        // replacement before index(owner_id, store_id) is dropped;
        // it is removed again at the end once unique(owner_id, name)
        // exists to serve as the FK index. Every step below is
        // guarded, so re-running after a partial DDL failure (store
        // FK/unique already dropped, owner/store index still present,
        // etc.) resumes safely; backfill + dedupe above are
        // idempotent no-ops then.
        $this->ensureOwnerIdIndex();

        if (Schema::hasColumn('brands', 'store_id')) {
            // Store FK before its unique index (1553 otherwise).
            if ($this->foreignKeyExists('brands', 'store_id')) {
                Schema::table('brands', function (Blueprint $table): void {
                    $table->dropForeign(['store_id']);
                });
            }
            if (Schema::hasIndex('brands', 'brands_store_id_name_unique')) {
                Schema::table('brands', function (Blueprint $table): void {
                    $table->dropUnique('brands_store_id_name_unique');
                });
            }
            // Owner FK now uses index(owner_id) (or the unique below
            // if a previous partial run already created it).
            if (Schema::hasIndex('brands', 'brands_owner_id_store_id_index')) {
                Schema::table('brands', function (Blueprint $table): void {
                    $table->dropIndex('brands_owner_id_store_id_index');
                });
            }
            Schema::table('brands', function (Blueprint $table): void {
                $table->dropColumn('store_id');
            });
        }

        if (! Schema::hasIndex('brands', 'brands_owner_id_name_unique')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->unique(['owner_id', 'name'], 'brands_owner_id_name_unique');
            });
        }

        // Cleanup: unique(owner_id, name) now serves as the owner_id
        // FK index, so the temporary plain index (and any leftover
        // owner/store index from a partial state) can go.
        if (Schema::hasIndex('brands', 'brands_owner_id_index')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->dropIndex('brands_owner_id_index');
            });
        }
        if (Schema::hasIndex('brands', 'brands_owner_id_store_id_index')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->dropIndex('brands_owner_id_store_id_index');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('brands')) {
            return;
        }

        // Mirror image of up(): after up(), unique(owner_id, name)
        // is the owner_id FK index, so dropping it first would fail
        // with error 1553. Add the plain replacement index before
        // dropping the unique; it is removed at the end once
        // index(owner_id, store_id) is restored.
        $this->ensureOwnerIdIndex();

        if (Schema::hasIndex('brands', 'brands_owner_id_name_unique')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->dropUnique('brands_owner_id_name_unique');
            });
        }

        if (! Schema::hasColumn('brands', 'store_id')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->ulid('store_id')->nullable()->after('owner_id');
            });
        }

        // Lossy restore: each brand goes back to its owner's
        // earliest store; merged duplicates stay merged. Only null
        // rows are filled, so a re-run after partial DDL resumes.
        $firstStoreByOwner = [];
        if (Schema::hasTable('stores')) {
            foreach (DB::table('stores')->orderBy('created_at')->orderBy('id')->get(['id', 'owner_id']) as $store) {
                $firstStoreByOwner[(string) $store->owner_id] ??= (string) $store->id;
            }
        }
        foreach (DB::table('brands')->whereNull('store_id')->get(['id', 'owner_id']) as $brand) {
            $storeId = $firstStoreByOwner[(string) $brand->owner_id] ?? null;
            if ($storeId !== null) {
                DB::table('brands')->where('id', $brand->id)->update(['store_id' => $storeId]);
            }
        }

        // Unique before the FK so the FK uses it as its index (as in
        // the original create) instead of MariaDB auto-creating a
        // separate brands_store_id_foreign index. Names are unique
        // per owner and each owner's brands land on one store, so
        // unique(store_id, name) cannot collide here.
        if (! Schema::hasIndex('brands', 'brands_store_id_name_unique')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->unique(['store_id', 'name'], 'brands_store_id_name_unique');
            });
        }
        if (! $this->foreignKeyExists('brands', 'store_id')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->foreign('store_id')->references('id')->on('stores')->nullOnDelete();
            });
        }
        if (! Schema::hasIndex('brands', 'brands_owner_id_store_id_index')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->index(['owner_id', 'store_id'], 'brands_owner_id_store_id_index');
            });
        }

        // Cleanup: index(owner_id, store_id) again serves as the
        // owner_id FK index and unique(store_id, name) as the
        // store_id FK index, so the temporary plain index (and any
        // auto-created FK index from a partial state) can go.
        if (Schema::hasIndex('brands', 'brands_owner_id_index')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->dropIndex('brands_owner_id_index');
            });
        }
        if (Schema::hasIndex('brands', 'brands_store_id_foreign')) {
            Schema::table('brands', function (Blueprint $table): void {
                $table->dropIndex('brands_store_id_foreign');
            });
        }
    }

    // Guarantee a surviving index leading with owner_id for its FK
    // (unique(owner_id, name) qualifies; else temporary plain index,
    // cleaned up by caller once a permanent one exists).
    private function ensureOwnerIdIndex(): void
    {
        if (Schema::hasIndex('brands', 'brands_owner_id_index')
            || Schema::hasIndex('brands', 'brands_owner_id_name_unique')) {
            return;
        }
        Schema::table('brands', function (Blueprint $table): void {
            $table->index(['owner_id'], 'brands_owner_id_index');
        });
    }

    private function foreignKeyExists(string $table, string $column): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            $columns = $foreignKey['columns'] ?? [];
            if (in_array($column, $columns, true)) {
                return true;
            }
        }

        return false;
    }

    private function backfillOwnerFromStore(): void
    {
        if (! Schema::hasTable('stores')) {
            return;
        }

        $storeOwners = DB::table('stores')->pluck('owner_id', 'id');

        DB::table('brands')
            ->whereNotNull('store_id')
            ->chunkById(500, function ($brands) use ($storeOwners): void {
                foreach ($brands as $brand) {
                    $ownerId = $storeOwners[(string) $brand->store_id] ?? null;
                    if ($ownerId !== null && (string) $brand->owner_id !== (string) $ownerId) {
                        DB::table('brands')->where('id', $brand->id)->update(['owner_id' => $ownerId]);
                    }
                }
            });
    }

    private function mergeDuplicateBrands(): void
    {
        $brands = DB::table('brands')
            ->orderByRaw('deleted_at IS NOT NULL')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'owner_id', 'name', 'deleted_at']);

        $keeperByKey = [];
        foreach ($brands as $brand) {
            $key = (string) $brand->owner_id.'|'.$this->normalizeName((string) $brand->name);
            if (! isset($keeperByKey[$key])) {
                $keeperByKey[$key] = (string) $brand->id;

                continue;
            }

            $keeperId = $keeperByKey[$key];
            $duplicateId = (string) $brand->id;

            if (Schema::hasTable('products') && Schema::hasColumn('products', 'brand_id')) {
                DB::table('products')
                    ->where('brand_id', $duplicateId)
                    ->update(['brand_id' => $keeperId]);
            }

            $this->repointJsonBrandIds($duplicateId, $keeperId);

            DB::table('brands')->where('id', $duplicateId)->delete();
        }
    }

    private function repointJsonBrandIds(string $duplicateId, string $keeperId): void
    {
        foreach ($this->jsonColumns as $table => $column) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            DB::table($table)
                ->where($column, 'like', '%'.$duplicateId.'%')
                ->chunkById(200, function ($rows) use ($table, $column, $duplicateId, $keeperId): void {
                    foreach ($rows as $row) {
                        $decoded = json_decode((string) $row->{$column}, true);
                        if (! is_array($decoded)) {
                            continue;
                        }
                        $changed = false;
                        $rewritten = $this->rewriteBrandId($decoded, $duplicateId, $keeperId, $changed);
                        if ($changed) {
                            DB::table($table)->where('id', $row->id)->update([
                                $column => json_encode($rewritten),
                            ]);
                        }
                    }
                });
        }
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function rewriteBrandId(array $value, string $duplicateId, string $keeperId, bool &$changed): array
    {
        foreach ($value as $key => $item) {
            if ($key === 'brand_id' && (string) $item === $duplicateId) {
                $value[$key] = $keeperId;
                $changed = true;
            } elseif (is_array($item)) {
                $value[$key] = $this->rewriteBrandId($item, $duplicateId, $keeperId, $changed);
            }
        }

        return $value;
    }

    private function normalizeName(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)));
    }
};
