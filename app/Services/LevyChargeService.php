<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\LevyCharge;
use App\Models\Property;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** The recurring charges an estate raises on its units. What they bill is worked out by {@see LevyBillingService}. */
class LevyChargeService extends CrudService
{
    protected string $model = LevyCharge::class;

    protected array $searchable = ['name'];

    protected array $filterable = ['propertyId', 'active', 'basis', 'cycle'];

    protected array $sortable = ['id', 'name', 'startDate', 'amount', 'active'];

    protected string $defaultSort = 'name';

    protected string $idPrefix = 'chg';

    protected array $createDefaults = ['active' => true, 'replacesServiceCharge' => false];

    protected function scopeQuery(Builder $query, User $user): Builder
    {
        return $this->scopeByProperty($query, $user);
    }

    protected function prepareForCreate(User $user, array $data): array
    {
        $data = parent::prepareForCreate($user, $data);

        abort_unless(Property::query()->whereKey($data['propertyId'] ?? null)->exists(), 422, 'That property does not exist.');

        $data['createdAt'] = now()->toDateString();

        return $this->shaped($data);
    }

    protected function prepareForUpdate(User $user, Model $record, array $data): array
    {
        return $this->shaped(array_merge($record->only(['basis', 'amount', 'typeRates', 'replacesServiceCharge']), $data));
    }

    /** A charge must carry exactly what its basis needs, and nothing the basis ignores. */
    private function shaped(array $data): array
    {
        $basis = $data['basis'] ?? null;

        if (in_array($basis, ['flat', 'per-sqm', 'budget'], true)) {
            abort_if((int) ($data['amount'] ?? 0) <= 0, 422, 'Give the yearly amount for this kind of charge.');
            $data['typeRates'] = null;
        } elseif ($basis === 'by-type') {
            $rates = array_filter((array) ($data['typeRates'] ?? []), fn ($v) => (int) $v > 0);
            abort_if($rates === [], 422, 'Give a yearly amount for at least one unit type.');
            $data['typeRates'] = $rates;
            $data['amount'] = null;
        } elseif ($basis === 'unit-figure') {
            // Each unit's own service-charge figure, which is what rent invoices used to carry: this charge takes that over.
            $data['amount'] = null;
            $data['typeRates'] = null;
            $data['replacesServiceCharge'] = true;
        }

        return $data;
    }

    protected function beforeDelete(User $user, Model $record): void
    {
        abort_if(Invoice::query()->where('chargeId', $record->id)->exists(), 422, 'This charge has invoices on record. Switch it off instead.');
    }
}
