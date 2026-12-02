<?php

namespace App\Models\Concerns;

use App\Models\Scopes\OrganizationScope;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Makes a model belong to exactly one organization: reads are filtered to the one being acted for, new rows are
 * stamped with it, and the owner of an existing row can never be changed.
 *
 * Whatever a client sends as `organizationId` is ignored while an organization is set: records are mass-assignable,
 * so without this a request could write into another customer's account.
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope(new OrganizationScope);

        static::creating(function (Model $model) {
            $tenancy = app(Tenancy::class);
            $current = $tenancy->unscoped() ? null : $tenancy->id();

            if ($current !== null) {
                $model->setAttribute('organizationId', $current);

                return;
            }

            if (blank($model->getAttribute('organizationId')) && static::organizationScopeIsStrict()) {
                throw new LogicException(static::class.' was created with no organization to put it in.');
            }
        });

        static::updating(function (Model $model) {
            if ($model->isDirty('organizationId')) {
                $model->setAttribute('organizationId', $model->getOriginal('organizationId'));
            }
        });
    }

    /** The owner is internal: it never appears in API payloads. */
    public function initializeBelongsToOrganization(): void
    {
        $this->makeHidden('organizationId');
    }

    /** Most models match nothing when no organization is set. Users override this: they are looked up to sign in. */
    public static function organizationScopeIsStrict(): bool
    {
        return true;
    }
}
