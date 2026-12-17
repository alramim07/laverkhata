<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\AuditLogger;
use App\Models\AuditLog;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;

final class AuditLoggerService implements AuditLogger
{
    private const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public function record(
        string $action,
        string $entityType,
        string $entityId,
        ?array $before,
        ?array $after,
        ?string $reason = null,
    ): AuditLog {
        $timestamp = now()->format('Y-m-d H:i:s');
        $previous = AuditLog::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $attributes = [
            'owner_id' => TenantContext::hasStore() ? TenantContext::owner()->id : null,
            'store_id' => TenantContext::hasStore() ? TenantContext::store()->id : null,
            'actor_id' => Auth::id(),
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before_json' => $this->encode($before),
            'after_json' => $this->encode($after),
            'reason' => $reason,
            'previous_hash' => $previous?->hash ?? self::GENESIS_HASH,
            'created_at' => $timestamp,
        ];

        $draft = new AuditLog($attributes);
        $attributes['hash'] = hash('sha256', $attributes['previous_hash'].$draft->canonicalPayload());

        return AuditLog::query()->create($attributes);
    }

    public function verifyChain(): bool
    {
        $expectedPrevious = self::GENESIS_HASH;

        foreach (AuditLog::query()->orderBy('created_at')->orderBy('id')->get() as $log) {
            if (! hash_equals($expectedPrevious, (string) $log->previous_hash)) {
                return false;
            }

            $expectedHash = hash('sha256', $log->previous_hash.$log->canonicalPayload());

            if (! hash_equals($expectedHash, (string) $log->hash)) {
                return false;
            }

            $expectedPrevious = (string) $log->hash;
        }

        return true;
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function encode(?array $data): ?string
    {
        if ($data === null) {
            return null;
        }

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
