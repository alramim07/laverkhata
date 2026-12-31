<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Customer;
use App\Models\Owner;
use App\Models\Store;
use App\Models\Supplier;
use App\Services\JournalService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Schema;

final class CreateContact
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly JournalService $journal,
    )
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function customer(Owner $owner, Store $store, array $data): Customer
    {
        $this->assertStoreOwnership($owner, $store);

        $attributes = [
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => trim((string) $data['name']),
            'mobile' => $this->nullableString($data['mobile'] ?? null),
            'alternate_mobile' => $this->nullableString($data['alternate_mobile'] ?? null),
            'address' => $this->nullableString($data['address'] ?? null),
            'date_of_birth' => $data['date_of_birth'] ?? null,
            'notes' => $this->nullableString($data['notes'] ?? null),
            'status' => 'active',
        ];
        if (Schema::hasColumn('customers', 'opening_due')) {
            $attributes['opening_due'] = (string) ($data['opening_due'] ?? '0');
        }
        $customer = Customer::query()->create($attributes);

        // Opening due entered after accounting start: Dr AR / Cr
        // Capital (no-op before the opening entry, which already
        // includes it in the suggestion).
        if (isset($attributes['opening_due']) && $this->journal->openingPosted((string) $owner->id)) {
            $this->journal->postOpeningBalance(
                (string) $owner->id,
                'customer_opening',
                (string) $customer->id,
                $this->journal->systemAccount((string) $owner->id, 'ar'),
                (string) $attributes['opening_due'],
                true,
                (string) $customer->id,
                null,
                (string) $store->id,
                'Opening due '.$customer->name,
            );
        }

        $this->auditLogger->record('customer.created', 'customer', $customer->id, null, [
            'name' => $customer->name,
            'mobile' => $customer->mobile,
            'store_id' => $store->id,
        ]);

        return $customer;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function supplier(Owner $owner, ?Store $store, array $data): Supplier
    {
        if ($store !== null) {
            $this->assertStoreOwnership($owner, $store);
        }

        // Suppliers are owner-wide shared; store_id only records where the
        // supplier was added from (null when added by the super admin).
        $supplier = Supplier::query()->withoutGlobalScopes()->create([
            'owner_id' => $owner->id,
            'store_id' => $store?->id,
            'name' => trim((string) $data['name']),
            'mobile' => $this->nullableString($data['mobile'] ?? null),
            'alternate_mobile' => $this->nullableString($data['alternate_mobile'] ?? null),
            'company_name' => $this->nullableString($data['company_name'] ?? null),
            'address' => $this->nullableString($data['address'] ?? null),
            'opening_due' => (string) ($data['opening_due'] ?? '0'),
            'notes' => $this->nullableString($data['notes'] ?? null),
            'status' => 'active',
        ]);

        // Opening due after accounting start: Dr Capital / Cr AP.
        if ($this->journal->openingPosted((string) $owner->id)) {
            $this->journal->postOpeningBalance(
            (string) $owner->id,
            'supplier_opening',
            (string) $supplier->id,
            $this->journal->systemAccount((string) $owner->id, 'ap'),
            (string) ($data['opening_due'] ?? '0'),
            false,
            null,
            (string) $supplier->id,
            $store?->id !== null ? (string) $store->id : null,
                'Opening due '.$supplier->name,
            );
        }

        $this->auditLogger->record('supplier.created', 'supplier', $supplier->id, null, [
            'name' => $supplier->name,
            'mobile' => $supplier->mobile,
            'store_id' => $store?->id,
        ]);

        return $supplier;
    }

    private function assertStoreOwnership(Owner $owner, Store $store): void
    {
        if ($store->owner_id !== $owner->id) {
            throw new AuthorizationException('This store does not belong to the owner.');
        }
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
