<?php

namespace App\Support;

use App\Models\Organization;
use Closure;
use LogicException;

/**
 * Which organization the code is acting for right now.
 *
 * Every organization-owned model is filtered to this one (OrganizationScope) and stamped with it when created, so
 * a request, job or command can only ever see and write its own customer's data. With no organization set, those
 * models answer nothing and refuse writes: forgetting to set one fails closed, it never reads across customers.
 *
 * It is set by the `org` middleware from the signed-in user, restored on queued jobs from the payload they were
 * dispatched with, and set per organization by the scheduled commands (see {@see self::eachActive()}).
 */
final class Tenancy
{
    private ?Organization $organization = null;

    private int $unscoped = 0;

    /** @var array<int,?Organization> what to go back to, for work that starts and ends in separate calls (queued jobs) */
    private array $stack = [];

    public function current(): ?Organization
    {
        return $this->organization;
    }

    public function id(): ?string
    {
        return $this->organization?->id;
    }

    public function require(): Organization
    {
        return $this->organization ?? throw new LogicException('No organization is set for this work.');
    }

    public function set(?Organization $organization): void
    {
        $this->organization = $organization;
    }

    /** Start acting for an organization until {@see self::leave()}. */
    public function enter(?Organization $organization): void
    {
        $this->stack[] = $this->organization;
        $this->organization = $organization;
    }

    public function leave(): void
    {
        if ($this->stack !== []) {
            $this->organization = array_pop($this->stack);
        }
    }

    /** True inside {@see self::withoutScope()}. */
    public function unscoped(): bool
    {
        return $this->unscoped > 0;
    }

    /**
     * Act for one organization for the length of the callback, then go back to whatever was set before.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Organization|string|null $organization, Closure $callback): mixed
    {
        if (is_string($organization)) {
            $organization = Organization::query()->findOrFail($organization);
        }

        $before = $this->organization;
        $this->organization = $organization;

        try {
            return $callback();
        } finally {
            $this->organization = $before;
        }
    }

    /**
     * See every organization's rows. Only for the few places that must look across customers by design: finding an
     * account by email before anyone is signed in, a payment gateway's webhook, platform administration.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withoutScope(Closure $callback): mixed
    {
        $this->unscoped++;

        try {
            return $callback();
        } finally {
            $this->unscoped--;
        }
    }

    /** Run the callback once for each organization that is in good standing (scheduled work). */
    public function eachActive(Closure $callback): void
    {
        $ids = Organization::query()->where('status', Organization::ACTIVE)->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            $this->run($id, fn () => $callback($this->require()));
        }
    }
}
