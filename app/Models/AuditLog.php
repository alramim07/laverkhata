<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class AuditLog extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $fillable = [
        'owner_id',
        'store_id',
        'actor_id',
        'action',
        'entity_type',
        'entity_id',
        'before_json',
        'after_json',
        'reason',
        'previous_hash',
        'hash',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Audit logs are append-only.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Audit logs are append-only.');
        });
    }

    /**
     * Ordered fields used for hash computation and verification.
     */
    public function canonicalPayload(): string
    {
        $attributes = $this->getAttributes();

        $canonical = [
            'owner_id' => $attributes['owner_id'] ?? null,
            'store_id' => $attributes['store_id'] ?? null,
            'actor_id' => $attributes['actor_id'] ?? null,
            'action' => $attributes['action'] ?? null,
            'entity_type' => $attributes['entity_type'] ?? null,
            'entity_id' => $attributes['entity_id'] ?? null,
            'before_json' => $attributes['before_json'] ?? null,
            'after_json' => $attributes['after_json'] ?? null,
            'reason' => $attributes['reason'] ?? null,
            'created_at' => $attributes['created_at'] ?? null,
        ];

        return json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
