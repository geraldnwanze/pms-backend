<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\AuditService;
use App\Services\PlatformService;
use App\Support\Plans;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/**
 * The operator's tool for an organization's plan: put it on a plan, mark it subscribed (paid, or activated by hand), or
 * put it back on a trial of so many days. The app's own screens can only choose a plan during a trial.
 */
class SetPlan extends Command
{
    protected $signature = 'pms:set-plan
        {organization : The organization (id or slug)}
        {plan : starter, growth, scale or enterprise}
        {--paid : Mark it subscribed: no trial, the plan\'s limits apply for good}
        {--trial-days= : Put it on a trial of this many days instead}';

    protected $description = 'Set an organization\'s plan, mark it subscribed, or restart its trial';

    public function handle(AuditService $audit, Tenancy $tenancy): int
    {
        $plan = (string) $this->argument('plan');
        if (! Plans::exists($plan)) {
            $this->error("There is no plan \"{$plan}\". Plans: ".implode(', ', array_keys(Plans::all())).'.');

            return self::FAILURE;
        }

        if ($this->option('paid') && $this->option('trial-days') !== null) {
            $this->error('Use --paid or --trial-days, not both.');

            return self::FAILURE;
        }

        $days = $this->option('trial-days');
        if ($days !== null && (! ctype_digit((string) $days) || (int) $days < 1)) {
            $this->error('--trial-days must be a whole number of days, 1 or more.');

            return self::FAILURE;
        }

        $given = (string) $this->argument('organization');
        $organization = Organization::query()->where('id', $given)->orWhere('slug', $given)->first();
        if (! $organization) {
            $this->error("There is no organization \"{$given}\".");

            return self::FAILURE;
        }

        $changes = ['plan' => $plan] + PlatformService::planChanges($this->option('paid') ? 'paid' : ($days !== null ? 'trial' : 'plan'), $days === null ? null : (int) $days);

        $was = $organization->plan;
        $organization->forceFill($changes)->save();

        $tenancy->run($organization, fn () => $audit->record('system', 'permission-change', 'Organization', $organization->id,
            "Set {$organization->name} to the ".Plans::name($plan).' plan (was '.(Plans::name($was) ?? 'none').') from the command line'
            .($this->option('paid') ? ', marked subscribed' : ($days !== null ? ", on a {$days}-day trial" : '')), source: 'Command line'));

        $this->info("{$organization->name}: ".Plans::name($plan).' plan, '.$organization->planState().'.');

        return self::SUCCESS;
    }
}
