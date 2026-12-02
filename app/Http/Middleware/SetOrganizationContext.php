<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `org` — from here on the request acts for the signed-in user's organization and no other (see Tenancy).
 * `org:none` — the request acts for no organization at all (public routes: nobody is signed in to say which).
 *
 * A user with no organization (platform staff) acts for none, so organization-owned data is out of reach. An
 * organization that has been suspended is locked out as a whole. Whatever was set before is put back afterwards.
 */
class SetOrganizationContext
{
    public function __construct(private readonly Tenancy $tenancy) {}

    public function handle(Request $request, Closure $next, string $mode = 'user'): Response
    {
        if ($mode === 'none') {
            return $this->tenancy->run(null, fn () => $next($request));
        }

        $user = $request->user();

        // Read afresh on every request: a copy remembered on the user could be out of date (module switches, suspension).
        $organization = $user?->organizationId ? Organization::query()->find($user->organizationId) : null;

        if ($organization && ! $organization->isActive()) {
            return $this->suspended($request, $organization, $user, $next);
        }

        return $this->tenancy->run($organization, fn () => $next($request));
    }

    /**
     * A suspended organization is locked out. The exception is one suspended for not paying: its superadmin may still reach the
     * billing screens (and sign out), because paying is the way back; everything else is refused, with a reason the app can show.
     */
    private function suspended(Request $request, Organization $organization, User $user, Closure $next): Response
    {
        if (! $organization->isSuspendedForNonPayment()) {
            return response()->json(['message' => 'This account is suspended. Contact support.', 'errors' => ['account' => ['suspended']]], 403);
        }

        if (! $user->isSuperAdmin()) {
            return response()->json(['message' => 'This account is suspended because its subscription is unpaid. Ask your account owner to update the payment.', 'errors' => ['account' => ['suspended']]], 403);
        }

        if ($request->is('api/v1/billing', 'api/v1/billing/*', 'api/v1/auth/me', 'api/v1/auth/logout')) {
            return $this->tenancy->run($organization, fn () => $next($request));
        }

        return response()->json(['message' => 'Your account is suspended because its subscription is unpaid. Update your card to restore access.', 'errors' => ['account' => ['suspended-for-non-payment']]], 402);
    }
}
