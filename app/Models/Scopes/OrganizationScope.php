<?php

namespace App\Models\Scopes;

use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Limits every query to the organization being acted for. See {@see Tenancy}. */
class OrganizationScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenancy = app(Tenancy::class);

        if ($tenancy->unscoped()) {
            return;
        }

        $id = $tenancy->id();

        if ($id !== null) {
            $builder->where($model->qualifyColumn('organizationId'), $id);

            return;
        }

        // No organization set. Most models then match nothing; users (who must be found to sign in) stay visible.
        if ($model::organizationScopeIsStrict()) {
            $builder->whereRaw('1 = 0');
        }
    }
}
