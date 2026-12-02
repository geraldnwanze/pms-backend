<?php

namespace App\Console\Concerns;

use App\Models\Organization;
use App\Support\Tenancy;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A scheduled command that works on customers' data runs once for each organization in good standing, acting for
 * that organization only (see Tenancy), so each uses its own settings, its own module switches and sees only its own
 * rows. A suspended organization is skipped. The command itself is written for one organization and does not change.
 */
trait RunsForEachOrganization
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = self::SUCCESS;

        app(Tenancy::class)->eachActive(function (Organization $organization) use (&$status, $input, $output) {
            $this->line("== {$organization->name}");

            $status = max($status, parent::execute($input, $output));
        });

        return $status;
    }
}
