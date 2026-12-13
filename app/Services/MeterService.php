<?php

namespace App\Services;

use App\Models\Lease;
use App\Models\Meter;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class MeterService extends CrudService
{
    protected string $model = Meter::class;

    protected array $searchable = ['meterNumber'];

    protected array $filterable = ['propertyId', 'unitId', 'type'];

    protected array $sortable = ['id', 'meterNumber', 'type', 'currentReading'];

    protected string $defaultSort = 'id';

    protected string $idPrefix = 'mtr';

    /** Every meter is prepaid, and a new one has no credit yet: the app does not bill meters by invoice. */
    protected array $createDefaults = ['history' => [], 'creditBalance' => 0];

    protected bool $tenantUnitScoped = true;

    protected function scopeQuery(Builder $query, User $user): Builder
    {
        return $this->scopeByProperty($query, $user);
    }

    /**
     * A meter shows what the people living in the unit use, so a tenant sees the meters of the unit they hold today —
     * not of one they rented once, which someone else now lives in. Same test as billing uses for "who holds the unit".
     */
    protected function tenantUnitIds(array $tenantIds)
    {
        $today = now()->toDateString();

        return Lease::query()->whereIn('tenantId', $tenantIds ?: ['__none__'])->whereIn('status', LeaseService::CURRENT)
            ->where('startDate', '<=', $today)->where('endDate', '>=', $today)->pluck('unitId');
    }

    protected function prepareForCreate(User $user, array $data): array
    {
        $data = parent::prepareForCreate($user, $data);

        // Whatever the client sends, a new meter starts with no credit, and a reading it arrives with is its starting point.
        $data['creditBalance'] = 0;
        if (($data['currentReading'] ?? null) !== null) {
            $data['billedReading'] = $data['currentReading'];
        }

        return $data;
    }

    /**
     * A meter's readings and history move only through addReading(), which keeps the previous/current pair and
     * the history in step. A plain edit may restate them but not change them — otherwise the figures a tenant
     * is billed from could be rewritten without a trace.
     */
    protected function prepareForUpdate(User $user, Model $record, array $data): array
    {
        foreach (['previousReading', 'currentReading'] as $field) {
            if (array_key_exists($field, $data)) {
                $same = $data[$field] === null ? $record->{$field} === null : abs((float) $data[$field] - (float) $record->{$field}) < 0.0005;
                abort_unless($same, 422, 'Record a new reading through /meters/{id}/readings.');
                unset($data[$field]);
            }
        }

        if (array_key_exists('history', $data)) {
            abort_unless(json_encode(array_values((array) $data['history'])) === json_encode(array_values((array) $record->history)), 422, 'Meter history cannot be edited; record a new reading instead.');
            unset($data['history']);
        }

        return $data;
    }

    /**
     * Record a new reading; rolls current → previous and appends to history.
     *
     * The meter is re-read under a row lock before it is changed — the same lock billing takes — so a reading is never
     * written from a stale copy: not over a billing marker that moved a moment ago (which would bill the same use
     * twice), and not over another reading logged at the same time (which would lose a history entry).
     */
    public function addReading(User $user, string $id, float $value, string $date, bool $alert = true): Meter
    {
        /** @var Meter $found */
        $found = $this->locate($user, $id);
        $this->authorize($user, 'update', $found);

        $userId = $user->id;

        $stored = DB::transaction(function () use ($id, $value, $date, $userId) {
            $meter = Meter::query()->whereKey($id)->lockForUpdate()->firstOrFail();

            // A meter turns use into naira at its rate, so without one a reading could not be charged and would be lost.
            abort_if((float) $meter->ratePerUnit <= 0, 422, 'Set the rate per unit on this meter before recording a reading: it is what the use is charged at.');

            $history = $meter->history ?? [];
            $history[] = ['date' => $date, 'value' => $value];

            $meter->update([
                'previousReading' => $meter->currentReading,
                'currentReading' => $value,
                'history' => $history,
            ]);

            // The use comes off the meter's credit in the same transaction (and under the same lock) as the reading is stored.
            app(MeterCreditService::class)->chargeUsage($meter->refresh(), $date, $userId);

            return $meter->refresh();
        });

        // The credit may have just run low or out: tell people (never failing the reading). Move-out readings ask not to, as the tenant is leaving.
        if ($alert) {
            try {
                app(CreditAlertService::class)->check($stored);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $stored;
    }

    /** Managing a meter's credit is a management action: whoever may edit the meter may do it. */
    public function assertMayBill(User $user, Meter $meter): void
    {
        $this->locate($user, $meter->id);
        $this->authorize($user, 'update', $meter);
    }
}
