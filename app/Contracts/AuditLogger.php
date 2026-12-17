<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\AuditLog;

interface AuditLogger
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function record(
        string $action,
        string $entityType,
        string $entityId,
        ?array $before,
        ?array $after,
        ?string $reason = null,
    ): AuditLog;

    public function verifyChain(): bool;
}
