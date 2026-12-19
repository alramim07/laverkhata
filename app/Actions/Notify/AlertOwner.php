<?php

declare(strict_types=1);

namespace App\Actions\Notify;

use App\Contracts\AuditLogger;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;

final class AlertOwner
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function execute(Owner $owner, Store $store, string $type, string $message, ?array $meta = null): Notification
    {
        if ($store->owner_id !== $owner->id) {
            throw new \InvalidArgumentException('Store does not belong to owner.');
        }

        $notification = Notification::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'type' => $type,
            'message' => $message,
            'meta_json' => $meta,
        ]);

        $this->audit->record('alert.created', 'notification', $notification->id, null, [
            'type' => $type,
            'message' => $message,
            'meta' => $meta,
        ]);

        return $notification;
    }

    public function markAsRead(Owner $owner, Notification $notification): void
    {
        if ($notification->owner_id !== $owner->id) {
            throw new \InvalidArgumentException('Notification does not belong to owner.');
        }

        $notification->read_at = now();
        $notification->save();

        $this->audit->record('alert.read', 'notification', $notification->id, ['read_at' => null], [
            'read_at' => now()->toISOString(),
        ]);
    }
}
