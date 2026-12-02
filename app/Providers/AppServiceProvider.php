<?php

namespace App\Providers;

use App\Models\Organization;
use App\Models\User;
use App\Policies\EntityPolicy;
use App\Support\EntityDocs;
use App\Support\EntityRegistry;
use App\Support\Modules;
use App\Support\Tenancy;
use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Who is being acted for. Scoped: a queue worker starts every job with none set.
        $this->app->scoped(Tenancy::class);

        $this->app->scoped(Modules::class);
    }

    public function boot(): void
    {
        // Every v1 resource authorizes through the single EntityPolicy.
        foreach (EntityRegistry::all() as $entity) {
            Gate::policy($entity['model'], EntityPolicy::class);
        }

        Gate::policy(User::class, EntityPolicy::class);

        $this->configureRateLimiting();
        $this->carryOrganizationIntoQueuedJobs();

        // The API docs (/docs/api): each generic resource route gets its own title, allowed roles and module.
        Scramble::configure()->withOperationTransformers(EntityDocs::apply(...));

        // Served in the local environment, and anywhere API_DOCS_PUBLIC=true (a staging site); never otherwise.
        Gate::define('viewApiDocs', fn ($user = null) => app()->environment('local') || (bool) config('scramble.public'));

        // `php artisan dev` already runs the server and a queue worker; the scheduled work needs its clock too.
        DevCommands::artisan('schedule:work', 'scheduler');
    }

    /**
     * A queued job (or broadcast, or queued mail) acts for the organization that dispatched it: its id travels in the
     * payload and is set again when a worker picks the job up. A job dispatched with none runs with none.
     */
    private function carryOrganizationIntoQueuedJobs(): void
    {
        Queue::createPayloadUsing(fn () => ['organizationId' => app(Tenancy::class)->id()]);

        Event::listen(JobProcessing::class, function (JobProcessing $event) {
            $id = $event->job->payload()['organizationId'] ?? null;
            $tenancy = app(Tenancy::class);

            // A job run on the spot (the sync queue) is already acting for its organization: no need to look it up again.
            $tenancy->enter($id === null ? null : ($tenancy->id() === $id ? $tenancy->current() : Organization::query()->find($id)));
        });

        // An exception is followed by a failure event, so only the first of the two ends the job's context.
        Event::listen(JobProcessed::class, fn () => app(Tenancy::class)->leave());
        Event::listen(JobExceptionOccurred::class, fn () => app(Tenancy::class)->leave());
    }

    /**
     * Brute-force / abuse limits on the unauthenticated auth endpoints. Each pairs a
     * tight per-account(+IP) bucket with a looser per-IP one, so one attacker can't
     * grind a single account nor spray many.
     */
    private function configureRateLimiting(): void
    {
        $account = fn (Request $r) => strtolower((string) $r->input('email')).'|'.$r->ip();

        // Password sign-in only. The local passwordless demo login (no email) is unthrottled.
        RateLimiter::for('auth-login', fn (Request $r) => $r->filled('email')
            ? [Limit::perMinute(5)->by($account($r)), Limit::perMinute(20)->by($r->ip())]
            : Limit::none());

        RateLimiter::for('auth-register', fn (Request $r) => [
            Limit::perMinute(5)->by($r->ip()),
            Limit::perHour(30)->by($r->ip()),
        ]);

        // Confirming an address: the token is the credential, so guard it against guessing.
        RateLimiter::for('email-verify', fn (Request $r) => [
            Limit::perMinute(10)->by($r->ip()),
            Limit::perMinute(5)->by(strtolower((string) $r->input('email')).'|'.$r->ip()),
        ]);

        // Asking for another confirmation email: each one is mail sent to a third party's inbox.
        RateLimiter::for('email-resend', fn (Request $r) => [
            Limit::perMinute(2)->by($r->user()?->id ?: $r->ip()),
            Limit::perHour(6)->by($r->user()?->id ?: $r->ip()),
        ]);

        // Forgot/reset password: also caps how many reset emails one address can be sent.
        RateLimiter::for('auth-recovery', fn (Request $r) => [
            Limit::perMinute(3)->by($account($r)),
            Limit::perMinute(20)->by($r->ip()),
        ]);
    }
}
