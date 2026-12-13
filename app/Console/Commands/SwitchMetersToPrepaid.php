<?php

namespace App\Console\Commands;

use App\Console\Concerns\RunsForEachOrganization;
use App\Models\Meter;
use App\Services\MeterCreditService;
use App\Services\UtilityBillingService;
use App\Support\Modules;
use Illuminate\Console\Command;
use Throwable;

/**
 * Moves the meters that are still billed by invoice over to prepaid, once. A meter with use read but not yet billed cannot be switched
 * (that use is the tenant's debt), so with `--bill-first` the unbilled use is billed first, exactly as the monthly bill run would; without
 * it such meters are listed and left alone. Meters with no rate cannot be switched either (the rate is what turns credit into units).
 */
class SwitchMetersToPrepaid extends Command
{
    use RunsForEachOrganization;

    protected $signature = 'pms:switch-meters-to-prepaid
        {--bill-first : Bill any use not yet billed (as the monthly run does) before switching}
        {--dry-run : List what would happen without changing anything}';

    protected $description = 'Switch postpaid meters to prepaid, optionally billing their unbilled use first';

    public function handle(MeterCreditService $credit, UtilityBillingService $billing): int
    {
        if (! app(Modules::class)->enabled('utilities')) {
            $this->line('Utilities are switched off for this customer; nothing to do.');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry-run');

        if ($this->option('bill-first')) {
            $r = $billing->run($dry);
            $this->line(($dry ? '[dry run] ' : '')."Billed unbilled use first: {$r['invoices']} invoice(s), {$r['meters']} meter(s), ₦".number_format($r['total']).'.');
            foreach ($r['skipped'] as $line) {
                $this->warn("  not billed: {$line}");
            }
        }

        $switched = 0;
        $left = 0;

        foreach (Meter::query()->where('prepaid', false)->orderBy('id')->get() as $meter) {
            $why = match (true) {
                (float) $meter->ratePerUnit <= 0 => 'it has no rate per unit',
                $meter->unbilledUnits > 0 => "{$meter->unbilledUnits} units are read but not billed",
                default => null,
            };

            if ($why) {
                $left++;
                $this->warn("  left postpaid: meter {$meter->meterNumber} ({$meter->id}): {$why}");

                continue;
            }

            if (! $dry) {
                try {
                    $credit->switchForSystem($meter->id);
                } catch (Throwable $e) {
                    $left++;
                    $this->warn("  left postpaid: meter {$meter->meterNumber} ({$meter->id}): {$e->getMessage()}");

                    continue;
                }
            }
            $switched++;
        }

        $this->info(($dry ? '[dry run] ' : '')."Meters: {$switched} ".($dry ? 'to switch' : 'switched').", {$left} left postpaid.");

        return self::SUCCESS;
    }
}
