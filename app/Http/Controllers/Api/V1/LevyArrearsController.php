<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Concerns\ApiResponses;
use App\Http\Controllers\Controller;
use App\Services\LevyArrearsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class LevyArrearsController extends Controller
{
    use ApiResponses;

    public function __construct(private readonly LevyArrearsService $arrears) {}

    /** GET /api/v1/levy-arrears?propertyId=&chargeId=&overdue=1&asOf=: who owes what on levies. */
    public function report(Request $request): JsonResponse
    {
        $data = $request->validate([
            'propertyId' => ['nullable', 'string'], 'chargeId' => ['nullable', 'string'],
            'overdue' => ['nullable', 'boolean'], 'asOf' => ['nullable', 'date'],
        ]);

        return $this->ok($this->arrears->report(
            $request->user(), $data['propertyId'] ?? null, $data['chargeId'] ?? null,
            isset($data['asOf']) ? Carbon::parse($data['asOf']) : null, (bool) ($data['overdue'] ?? true),
        ), 'Levy arrears retrieved.');
    }

    /** GET /api/v1/units/{id}/levy-statement: one unit's levy invoices, payments, position and notices. */
    public function statement(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['asOf' => ['nullable', 'date']]);

        return $this->ok($this->arrears->statement($request->user(), $id, isset($data['asOf']) ? Carbon::parse($data['asOf']) : null), 'Levy statement retrieved.');
    }

    /** GET /api/v1/demand-notices?propertyId=: the notices already sent. */
    public function notices(Request $request): JsonResponse
    {
        $data = $request->validate(['propertyId' => ['nullable', 'string']]);

        return $this->ok($this->arrears->notices($request->user(), $data['propertyId'] ?? null), 'Demand notices retrieved.');
    }

    /** POST /api/v1/demand-notices {unitIds[], note?, force?}: send a demand notice for each unit's overdue levies. */
    public function issue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unitIds' => ['required', 'array', 'min:1', 'max:200'], 'unitIds.*' => ['string'],
            'note' => ['nullable', 'string', 'max:500'], 'force' => ['nullable', 'boolean'],
        ]);

        return $this->ok($this->arrears->issueNotices($request->user(), $data['unitIds'], $data['note'] ?? null, (bool) ($data['force'] ?? false)), 'Demand notices processed.');
    }
}
