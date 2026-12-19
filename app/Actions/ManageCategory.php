<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Category;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class ManageCategory
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    public function create(Owner $owner, Store $store, string $name): Category
    {
        $this->assertStoreOwnership($owner, $store);

        $category = Category::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => trim($name),
            'status' => 'active',
        ]);

        $this->auditLogger->record('category.created', 'category', $category->id, null, [
            'name' => $category->name,
            'store_id' => $store->id,
        ]);

        return $category;
    }

    public function archive(Owner $owner, Category $category): Category
    {
        if ($category->owner_id !== $owner->id) {
            throw new AuthorizationException('You may not archive this category.');
        }

        if ($category->products()->exists()) {
            throw new InvalidArgumentException('CATEGORY_IN_USE');
        }

        $before = ['name' => $category->name, 'status' => $category->status];
        $category->archive();

        $this->auditLogger->record('category.archived', 'category', $category->id, $before, [
            'status' => 'archived',
        ]);

        return $category;
    }

    private function assertStoreOwnership(Owner $owner, Store $store): void
    {
        if ($store->owner_id !== $owner->id) {
            throw new AuthorizationException('This store does not belong to the owner.');
        }
    }
}
