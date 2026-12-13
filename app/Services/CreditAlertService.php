<?php

namespace App\Services;

use App\Models\Lease;
use App\Models\Meter;
use App\Models\Unit;
use App\Support\Modules;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Tells people when a prepaid meter's credit is running low or has run out.
 *
 * It speaks when things get worse (fine to low, fine or low to out), not on every reading, and then reminds every few days while the credit
 * stays low or out; a top-up that makes it fine again resets it, so the next time it runs low they hear about it. The tenant who holds the
 * unit is told in the app, and the managers are told when a meter has run out. A unit nobody holds is left alone: there is nobody to tell,
 * and nothing to chase. (Email is not used yet, as with the other notices.)
 */
class CreditAlertService
{
    /** While a meter stays low or out, remind this often. */
    public const REMIND_EVERY_DAYS = 3;

    private const RANK = ['low' => 1, 'out' => 2];

    public function __construct(private NotificationService $notifications) {}

    /** Look at a meter after anything that could change its credit (a reading, a top-up, an adjustment, a refund) and speak if it got worse. */
    public function check(Meter|string $meter, ?Carbon $today = null): void
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $meter = Meter::query()->find($meter instanceof Meter ? $meter->id : $meter);
        if (! $meter || ! $meter->prepaid || ! app(Modules::class)->enabled('utilities')) {
            return;
        }

        $state = $meter->creditState;
        $told = $meter->creditAlert;

        if (! in_array($state, ['low', 'out'], true)) {
            $this->remember($meter, null, null);          // fine again: forget, so the next time it runs low is news

            return;
        }

        $holder = $this->holder($meter, $today);
        if ($meter->unitId && ! $holder) {
            $this->remember($meter, null, null);          // nobody lives there: nobody to tell

            return;
        }

        if ($told === null || self::RANK[$state] > self::RANK[$told]) {
            $this->tell($meter, $state, $holder, false, $today);
            $this->remember($meter, $state, $today->toDateString());

            return;
        }

        if (self::RANK[$state] < self::RANK[$told]) {
            $this->remember($meter, $state, $meter->creditAlertedOn);     // improved but still not fine: no news, but the next worsening is
        }
    }

    /**
     * The daily run: for every meter still low or out, remind once REMIND_EVERY_DAYS have passed since people were last told.
     *
     * @return array{checked:int,reminded:int}
     */
    public function remind(?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $out = ['checked' => 0, 'reminded' => 0];

        foreach (Meter::query()->where('prepaid', true)->whereNotNull('creditAlert')->orderBy('id')->get() as $meter) {
            $out['checked']++;
            $this->check($meter, $today);
            $meter->refresh();

            $state = $meter->creditState;
            if (! in_array($state, ['low', 'out'], true) || $meter->creditAlert === null) {
                continue;
            }
            // Told within the last few days, news just now included (check() above stamps today's date): not yet time to remind.
            if ($meter->creditAlertedOn && Carbon::parse($meter->creditAlertedOn)->startOfDay()->addDays(self::REMIND_EVERY_DAYS)->gt($today)) {
                continue;
            }

            $this->tell($meter, $state, $this->holder($meter, $today), true, $today);
            $this->remember($meter, $state, $today->toDateString());
            $out['reminded']++;
        }

        return $out;
    }

    // ---- Internals -------------------------------------------------------------------------------------------------------

    private function remember(Meter $meter, ?string $state, ?string $on): void
    {
        if ($meter->creditAlert === $state && $meter->creditAlertedOn === $on) {
            return;
        }

        $meter->forceFill(['creditAlert' => $state, 'creditAlertedOn' => $on])->save();
    }

    /** The tenant who holds the meter's unit today, or null (a common-area meter has no unit, and so no tenant). */
    private function holder(Meter $meter, Carbon $today): ?string
    {
        if (! $meter->unitId) {
            return null;
        }

        return Lease::query()->where('unitId', $meter->unitId)->whereIn('status', LeaseService::CURRENT)
            ->where('startDate', '<=', $today->toDateString())->where('endDate', '>=', $today->toDateString())
            ->orderByDesc('startDate')->value('tenantId');
    }

    private function tell(Meter $meter, string $state, ?string $tenantId, bool $reminder, Carbon $today): void
    {
        try {
            $day = $today->format('Ymd');
            $what = $meter->type;
            $link = '/portal/utilities?meter='.$meter->id;

            if ($tenantId) {
                $left = $state === 'low'
                    ? ($meter->daysLeft !== null && $meter->daysLeft >= 1 ? "about {$meter->daysLeft} day".($meter->daysLeft === 1 ? '' : 's') : 'less than a day')
                    : null;

                $this->notifications->push([
                    'id' => "ntf_credit_{$meter->id}_{$state}_{$day}_t",
                    'kind' => 'payment',
                    'title' => $state === 'out'
                        ? ($reminder ? "Reminder: your {$what} credit has run out" : "Your {$what} credit has run out")
                        : ($reminder ? "Reminder: your {$what} credit is running low" : "Your {$what} credit is running low"),
                    'body' => $state === 'out'
                        ? ((int) $meter->creditBalance < 0
                            ? "Meter {$meter->meterNumber} has been used ₦".number_format(-(int) $meter->creditBalance).' past its credit. Top up to pay that off and keep your supply.'
                            : "Meter {$meter->meterNumber} has no credit left. Top up to keep your supply.")
                        : "Meter {$meter->meterNumber} has ₦".number_format((int) $meter->creditBalance)." left, enough for {$left} at your recent use. Top up to avoid running out.",
                    'forUserId' => $tenantId,
                    'link' => $link,
                ]);
            }

            // The managers hear when a meter has run out; low credit is the tenant's to act on.
            if ($state === 'out') {
                $unit = $meter->unitId ? (Unit::query()->whereKey($meter->unitId)->value('code') ?? '') : '';
                $this->notifications->push([
                    'id' => "ntf_credit_{$meter->id}_out_{$day}_m",
                    'kind' => 'system',
                    'title' => $reminder ? 'A meter is still out of credit' : 'A meter is out of credit',
                    'body' => "{$meter->meterNumber}".($unit ? " (unit {$unit})" : ' (common area)').' has no credit left'.((int) $meter->creditBalance < 0 ? ' and is overdrawn by ₦'.number_format(-(int) $meter->creditBalance) : '').'.',
                    'forRole' => 'manager',
                    'link' => '/utilities?credit=out',
                ]);
            }
        } catch (Throwable $e) {
            report($e);                                    // an alert that cannot be sent must never fail the reading or the top-up behind it
        }
    }
}
