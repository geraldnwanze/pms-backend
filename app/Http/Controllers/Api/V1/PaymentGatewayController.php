<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Concerns\ApiResponses;
use App\Http\Controllers\Controller;
use App\Services\PaystackConnectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer's own Paystack account, the one their tenants' rent is paid into. */
class PaymentGatewayController extends Controller
{
    use ApiResponses;

    public function __construct(private readonly PaystackConnectionService $paystack) {}

    /** Whether an account is connected, in which mode, and where its webhooks go. Administrators; never the secret key. */
    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403, 'Only an administrator can see the payment account.');

        return $this->ok($this->paystack->describe(), 'Paystack.');
    }

    /** Connect (or replace) the account. The account's superadmin only: these keys move money. */
    public function connect(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only the account\'s superadmin can connect a payment account.');

        $data = $request->validate([
            'publicKey' => ['required', 'string', 'max:200'],
            'secretKey' => ['required', 'string', 'max:200'],
        ]);

        return $this->ok($this->paystack->connect($request->user(), $data['publicKey'], $data['secretKey']), 'Paystack connected.');
    }

    public function disconnect(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only the account\'s superadmin can disconnect the payment account.');

        return $this->ok($this->paystack->disconnect($request->user()), 'Paystack disconnected.');
    }
}
