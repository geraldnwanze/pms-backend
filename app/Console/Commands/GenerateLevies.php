<?php

namespace App\Console\Commands;

use App\Console\Concerns\RunsForEachOrganization;
use App\Services\LevyBillingService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Raises each active levy charge's invoices for the coming (or current) billing period. Runs daily with the rent invoices
 * and is safe to re-run: a charge is never billed twice for the same unit and period.
 */
class GenerateLevies extends Command
{
    use RunsForEachOrganization;

    protected $signature = 'pms:generate-levies
        {--dry-run : List the invoices that would be issued without issuing any}
        {--date= : Pretend today is this date (YYYY-MM-DD) — not in production}';

    protected $description = 'Issue service-charge and levy invoices for upcoming billing periods (daily)';

    public function handle(LevyBillingService $levies): int
    {
        if ($this->option('date') && app()->environment('production')) {
            $this->error('--date is a testing switch and is disabled in production.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $result = $levies->run($dry, $this->option('date') ? Carbon::parse($this->option('date')) : null);

        foreach ($result['log'] as $line) {
            $this->line("  {$line}");
        }

        $this->info(($dry ? '[dry run] ' : '')."Levies: {$result['created']} ".($dry ? 'to issue' : 'issued').", {$result['skipped']} already invoiced, "
            ."{$result['unbillable']} unit(s) with nobody to bill.");

        return self::SUCCESS;
    }
}
