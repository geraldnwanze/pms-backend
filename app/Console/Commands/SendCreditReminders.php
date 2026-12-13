<?php

namespace App\Console\Commands;

use App\Console\Concerns\RunsForEachOrganization;
use App\Services\CreditAlertService;
use App\Support\Modules;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Reminds the tenants (and managers) of prepaid meters that are still low or out of credit, every few days. The first alert is sent at the
 * moment a reading or a top-up changes the credit; this only repeats it. Safe to run again the same day: a meter is reminded once a day at most.
 */
class SendCreditReminders extends Command
{
    use RunsForEachOrganization;

    protected $signature = 'pms:credit-reminders {--date= : Pretend today is this date (YYYY-MM-DD) — not in production}';

    protected $description = 'Remind about prepaid meters that are still low or out of credit (daily)';

    public function handle(CreditAlertService $alerts): int
    {
        if ($this->option('date') && app()->environment('production')) {
            $this->error('--date is a testing switch and is disabled in production.');

            return self::FAILURE;
        }

        if (! app(Modules::class)->enabled('utilities')) {
            $this->line('Utilities are switched off for this customer; nothing to do.');

            return self::SUCCESS;
        }

        $r = $alerts->remind($this->option('date') ? Carbon::parse($this->option('date')) : null);
        $this->info("Credit reminders: {$r['reminded']} sent, {$r['checked']} meter(s) low or out.");

        return self::SUCCESS;
    }
}
