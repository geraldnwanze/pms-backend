<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Concerns\ApiResponses;
use App\Http\Controllers\Controller;
use App\Models\LevyCharge;
use App\Services\LevyBillingService;
use App\Services\LevyChargeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LevyChargeController extends Controller
{
    use ApiResponses;

    /** GET /api/v1/levy-charges/{id}/preview: what the charge's next period would bill, unit by unit. Bills nothing. */
    public function preview(Request $request, string $id, LevyChargeService $charges, LevyBillingService $levies): JsonResponse
    {
        /** @var LevyCharge $charge */
        $charge = $charges->find($request->user(), $id);        // refuses a charge this user may not see

        return $this->ok($levies->preview($charge), 'Levy preview retrieved.');
    }
}
