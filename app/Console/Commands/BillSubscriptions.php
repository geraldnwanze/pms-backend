<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/**
 * Collects the monthly subscription charges that are due: charges each customer's saved card, retries the ones that failed, settles
 * the ones whose answer was lost, ends cancelled subscriptions at the end of their paid month, and suspends accounts that have not
 * paid for too long. Runs daily; safe to run again the same day (a charge is never repeated).
 *
 * Unlike the commands that work inside each customer's data, this one is about the customers themselves, so it looks across all of
 * them (including suspended ones, which are exactly the ones that may be about to pay).
 */
class BillSubscriptions extends Command
{
    protected $signature = 'pms:bill-subscriptions';

    protected $description = 'Charge due subscription renewals, retry failures, and suspend accounts that have not paid (daily)';

    public function handle(Tenancy $tenancy, SubscriptionService $subscriptions): int
    {
        $ids = $tenancy->withoutScope(fn () => Subscription::query()->whereIn('status', ['active', 'past_due'])->distinct()->orderBy('organizationId')->pluck('organizationId'));

        $total = ['charged' => 0, 'paid' => 0, 'failed' => 0, 'pending' => 0, 'cancelled' => 0, 'suspended' => 0, 'reconciled' => 0];

        foreach ($ids as $id) {
            $organization = Organization::query()->find($id);
            if (! $organization) {
                continue;
            }

            // A customer an operator has suspended is not charged: it cannot use the service, and why it was suspended is the operator's to settle.
            // (One suspended for not paying is exactly who should be charged: paying is the way back.)
            if (! $organization->isActive() && ! $organization->isSuspendedForNonPayment()) {
                continue;
            }

            try {
                $stats = $tenancy->run($organization, fn () => $subscriptions->runForCurrentOrganization());
            } catch (\Throwable $e) {
                // One customer's trouble must not stop everyone else being billed.
                report($e);
                $this->error("{$organization->name}: {$e->getMessage()}");

                continue;
            }

            foreach ($stats as $k => $n) {
                $total[$k] += $n;
            }
        }

        $this->info(sprintf(
            'Subscriptions: %d charged (%d paid, %d failed, %d unconfirmed), %d reconciled, %d ended, %d suspended.',
            $total['charged'], $total['paid'], $total['failed'], $total['pending'], $total['reconciled'], $total['cancelled'], $total['suspended'],
        ));

        return self::SUCCESS;
    }
}
