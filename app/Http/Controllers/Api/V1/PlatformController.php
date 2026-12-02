<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Concerns\ApiResponses;
use App\Http\Controllers\Controller;
use App\Services\PlatformService;
use App\Support\Plans;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The platform console: for the people who run the service (see EnsurePlatformOperator). It reads customers' business, never their data.
 */
class PlatformController extends Controller
{
    use ApiResponses;

    public function __construct(private readonly PlatformService $platform) {}

    public function overview(): JsonResponse
    {
        return $this->ok($this->platform->overview(), 'Overview.');
    }

    public function organizations(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'state' => ['nullable', Rule::in(['trialing', 'subscribed', 'past_due', 'lapsed', 'expired'])],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->platform->organizations($filters);

        return $this->ok($result['data'], 'Customers.', $result['meta']);
    }

    public function organization(string $id): JsonResponse
    {
        return $this->ok($this->platform->organization($id), 'Customer.');
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']]);
        $this->platform->suspend($request->user(), $id, trim($data['note']));

        return $this->ok($this->platform->organization($id), 'Customer suspended.');
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['extendDays' => ['nullable', 'integer', 'min:1', 'max:365']]);
        $result = $this->platform->restore($request->user(), $id, isset($data['extendDays']) ? (int) $data['extendDays'] : null);

        return $this->ok($this->platform->organization($id), 'Customer restored.', ['warning' => $result['warning']]);
    }

    public function extendTrial(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:365']]);
        $this->platform->extendTrial($request->user(), $id, (int) $data['days']);

        return $this->ok($this->platform->organization($id), 'Trial extended.');
    }

    public function extendPaid(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:365']]);
        $this->platform->extendPaid($request->user(), $id, (int) $data['days']);

        return $this->ok($this->platform->organization($id), 'Paid period extended.');
    }

    public function setPlan(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'plan' => ['required', 'string', Rule::in(array_keys(Plans::all()))],
            'mode' => ['required', Rule::in(['plan', 'paid', 'trial'])],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);
        $this->platform->setPlan($request->user(), $id, $data['plan'], $data['mode'], isset($data['days']) ? (int) $data['days'] : null);

        return $this->ok($this->platform->organization($id), 'Plan set.');
    }

    public function activity(): JsonResponse
    {
        return $this->ok($this->platform->activity(), 'Activity.');
    }
}
