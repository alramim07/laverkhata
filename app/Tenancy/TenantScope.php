<?php

declare(strict_types=1);

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! TenantContext::hasStore()) {
            // Fail closed: an unscoped query must never return tenant data.
            $builder->whereNull($model->qualifyColumn('id'));

            return;
        }

        $builder
            ->where($model->qualifyColumn('store_id'), TenantContext::store()->id)
            ->where($model->qualifyColumn('owner_id'), TenantContext::owner()->id);
    }
}
