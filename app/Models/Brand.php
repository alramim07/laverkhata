<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Brands are shared owner-wide across all of the owner's stores (same
 * sharing model as suppliers). There is deliberately no store_id and no
 * TenantScope: every brand query must filter by owner_id explicitly, so
 * a brand created once is visible and usable in every store of that
 * owner, and never visible to another owner.
 */
class Brand extends Model
{
    use HasFactory;
    use HasUlids;
    use SoftDeletes;

    protected $fillable = [
        'owner_id',
        'name',
        'status',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * @param  Builder<Brand>  $query
     * @return Builder<Brand>
     */
    public function scopeForOwner(Builder $query, string $ownerId): Builder
    {
        return $query->where('owner_id', $ownerId);
    }

    /** Trim and collapse inner whitespace; casing is preserved. */
    public static function cleanName(string $name): string
    {
        return (string) preg_replace('/\s+/u', ' ', trim($name));
    }

    /** Case-insensitive comparison key for the per-owner unique name. */
    public static function normalizeName(string $name): string
    {
        return mb_strtolower(self::cleanName($name));
    }

    /**
     * Products using this brand in any of the owner's stores, including
     * soft-deleted products (restoring one must not resurrect a brand
     * reference to a removed brand).
     */
    public function isInUse(): bool
    {
        return $this->products()
            ->withoutGlobalScope(TenantScope::class)
            ->withTrashed()
            ->exists();
    }

    public function archive(): bool
    {
        if ($this->isInUse()) {
            return false;
        }

        return (bool) $this->delete();
    }
}
