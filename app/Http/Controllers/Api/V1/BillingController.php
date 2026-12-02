<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Concerns\ApiResponses;
use App\Http\Controllers\Controller;
use App\Services\PlanService;
use App\Services\SubscriptionService;
use App\Support\Plans;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The plans on offer, and the signed-in organization's own plan and subscription. */
class BillingController extends Controller
{
    use ApiResponses;

    public function __construct(private readonly PlanService $plans, private readonly SubscriptionService $subscriptions) {}

    /** The catalogue, for a pricing page or the sign-up form. Public. */
    public function catalogue(): JsonResponse
    {
        return $this->ok(['plans' => Plans::catalogue(), 'trialDays' => (int) config('plans.trial.days'), 'currency' => config('plans.currency')], 'Plans.');
    }

    /** @return array<string,mixed> */
    private function everything(): array
    {
        return ['current' => $this->plans->summary(), 'plans' => Plans::catalogue(), 'charges' => $this->subscriptions->history()];
    }

    private function superadminOnly(Request $request): void
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only the account\'s superadmin can do this.');
    }

    /** This organization's plan, subscription, usage and billing history. Administrators only: it is the account's business. */
    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403, 'Only an administrator can see the plan.');

        return $this->ok($this->everything(), 'Plan.');
    }

    /** Choose a plan: free while on the trial; for a paying account a bigger plan is charged now and a smaller one waits for the renewal. */
    public function choose(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only the account\'s superadmin can change the plan.');

        $data = $request->validate(['plan' => ['required', 'string']]);
        $change = null;
        $this->plans->choose($request->user(), $data['plan'], $change);

        return $this->ok($this->everything(), 'Plan updated.', $change === null ? null : ['change' => $change]);
    }

    /** Start paying for a plan: returns the Paystack checkout to send the customer to. */
    public function subscribe(Request $request): JsonResponse
    {
        $this->superadminOnly($request);
        $data = $request->validate(['plan' => ['required', 'string']]);

        return $this->ok($this->subscriptions->subscribe($request->user(), $data['plan']), 'Checkout started.');
    }

    /** Start replacing the card: returns the Paystack checkout (a small charge, refunded). */
    public function card(Request $request): JsonResponse
    {
        $this->superadminOnly($request);

        return $this->ok($this->subscriptions->startCardUpdate($request->user()), 'Checkout started.');
    }

    /** The customer is back from Paystack: confirm the payment (the webhook may have done it already). */
    public function verify(Request $request): JsonResponse
    {
        $this->superadminOnly($request);
        $data = $request->validate(['reference' => ['required', 'string', 'max:120']]);

        abort_unless(SubscriptionService::isBillingReference($data['reference']), 404, 'Unknown payment.');
        $result = $this->subscriptions->complete($data['reference'], $request->user());

        return $this->ok($this->everything() + ['result' => $result], $result['message']);
    }

    /** Stop renewing at the end of the paid month. Everything stays until then. */
    public function cancel(Request $request): JsonResponse
    {
        $this->superadminOnly($request);
        $this->subscriptions->cancel($request->user());

        return $this->ok($this->everything(), 'The subscription will end when the paid month does.');
    }

    public function resume(Request $request): JsonResponse
    {
        $this->superadminOnly($request);
        $this->subscriptions->resume($request->user());

        return $this->ok($this->everything(), 'The subscription will continue.');
    }
}
