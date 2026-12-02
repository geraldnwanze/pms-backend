<?php

namespace App\Services;

use App\Models\Organization;
use Illuminate\Support\Str;

/** Creating customer accounts (organizations). */
class OrganizationService
{
    /** A new organization in good standing, with its own profile, every module on, and a unique address-safe slug. */
    public function create(string $name): Organization
    {
        $name = trim($name);

        return Organization::query()->create([
            'id' => 'org_'.Str::lower(Str::random(12)),
            'name' => $name,
            'slug' => $this->uniqueSlug($name),
            'status' => Organization::ACTIVE,
            'settings' => ['organization' => ['name' => $name]],
            'modules' => ['disabled' => []],
            // Every new customer starts on a free trial of the trial plan.
            'plan' => config('plans.trial.plan'),
            'trialEndsAt' => now()->addDays((int) config('plans.trial.days'))->toIso8601String(),
            'createdAt' => now()->toIso8601String(),
        ]);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'organization', 40, '');
        $slug = $base;

        while (Organization::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(4));
        }

        return $slug;
    }
}
