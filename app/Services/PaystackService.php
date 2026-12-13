<?php

namespace App\Services;

use App\Models\AutoDebitSetup;
use App\Models\BillingCharge;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Meter;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\FrontendUrl;
use App\Support\Modules;
use App\Support\Tenancy;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Paystack online payments (redirect checkout + verify + webhook).
 *
 * Flow: initialize() creates a Payment in `initiated` state and hands the SPA a
 * hosted checkout URL. When the tenant returns, or when the `charge.success`
 * webhook fires, verify() confirms the transaction with Paystack and — on
 * success — hands off to PaymentService::settle() (idempotent), which applies
 * the money to the invoice and fires the usual notifications/emails.
 */
class PaystackService
{
    public function __construct(
        private PaymentService $payments,
        private NotificationService $notifications,
    ) {}

    /** True for the instance made by {@see self::platform()}: it uses the platform's own account, not a customer's. */
    private bool $platformAccount = false;

    /**
     * The platform's own Paystack account (`PAYSTACK_*` in the server's config). It is for what customers pay *us* (their
     * subscriptions) and nothing else: a customer's rent is never collected into it.
     */
    public function platform(): static
    {
        $clone = clone $this;
        $clone->platformAccount = true;

        return $clone;
    }

    /** Whether Paystack can be used: for the platform instance, its configured keys; otherwise the keys the customer has connected. */
    public function configured(): bool
    {
        return filled($this->secret());
    }

    /**
     * The secret key in use. Read from the stored row on every call (not remembered), so a key that was just connected, changed or
     * removed is the one used straight away, and one service can serve several customers in turn. There is deliberately no fallback to
     * the platform's key: a customer who has not connected Paystack has no online payments.
     */
    private function secret(): ?string
    {
        if ($this->platformAccount) {
            return config('services.paystack.secret_key');
        }

        $id = app(Tenancy::class)->id();
        if ($id === null) {
            return null;
        }

        try {
            return Organization::query()->whereKey($id)->value('paystackSecretKey');
        } catch (DecryptException $e) {
            Log::error('Paystack: the stored secret key could not be decrypted (was the app key changed?)', ['organization' => $id]);

            return null;
        }
    }

    /**
     * Check a secret key with Paystack before it is kept. Never logs or returns the key.
     *
     * @return array{ok:bool,message:?string}
     */
    public function probe(string $secret): array
    {
        try {
            $response = Http::baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))->withToken($secret)->acceptJson()->timeout(15)->get('/balance');
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'We could not reach Paystack to check the key. Try again in a moment.'];
        }

        return $response->ok() && $response->json('status')
            ? ['ok' => true, 'message' => null]
            : ['ok' => false, 'message' => 'Paystack did not accept that secret key.'];
    }

    private function api()
    {
        return Http::baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))
            ->withToken((string) $this->secret())
            ->acceptJson()
            ->timeout(20);
    }

    /**
     * Start a checkout for one invoice. Returns the hosted-page URL + reference.
     *
     * @return array{authorizationUrl:string,reference:string,payment:Payment}
     */
    public function initialize(User $user, string $invoiceId, ?int $amount = null, bool $saveCard = false): array
    {
        abort_unless($this->configured(), 503, 'Online payments are not configured.');
        abort_if($saveCard && $user->isHouseholdOnly(), 403, 'Only the tenant can save a card for auto-debit.');

        /** @var Invoice $invoice */
        $invoice = Invoice::query()->findOrFail($invoiceId);

        abort_unless(
            in_array($invoice->tenantId, $user->tenantRecordIds(), true),
            403,
            'You can only pay your own invoices.',
        );
        abort_if($invoice->status === 'cancelled', 422, 'This invoice has been cancelled.');

        $outstanding = max(0, (int) $invoice->total - (int) $invoice->amountPaid);
        abort_if($outstanding <= 0, 422, 'This invoice is already settled.');

        // Block a second attempt while another payment on this invoice is open.
        $this->payments->assertNoOpenPayment($invoice->id);

        $amount = $amount ? (int) $amount : $outstanding;
        abort_if($amount <= 0 || $amount > $outstanding, 422, 'Amount must be between ₦1 and ₦'.number_format($outstanding).'.');

        $tenant = Tenant::query()->find($invoice->tenantId);
        $email = $tenant?->email ?: $user->email;
        $reference = 'PSK-'.Str::upper(Str::random(18));

        $id = 'pay_'.Str::lower(Str::random(12));
        $payment = Payment::query()->create([
            'id' => $id,
            'code' => 'PAY-'.Str::upper(substr($id, -5)),
            'invoiceId' => $invoice->id,
            'leaseId' => $invoice->leaseId,
            'unitId' => $invoice->unitId,
            'propertyId' => $invoice->propertyId,
            'tenantId' => $invoice->tenantId,
            'type' => 'rent',
            'method' => 'online',
            'amount' => $amount,
            'paymentDate' => now()->toDateString(),
            'reference' => $reference,
            'payerName' => $tenant?->name ?? $user->name,
            'description' => "Online payment for invoice {$invoice->code}",
            'status' => 'initiated',
            'submittedAt' => now()->toIso8601String(),
            'gateway' => 'paystack',
            'gatewayReference' => $reference,
            'saveCard' => $saveCard,
        ]);

        $response = $this->api()->post('/transaction/initialize', [
            'email' => $email,
            'amount' => $amount * 100, // kobo
            'currency' => 'NGN',
            'reference' => $reference,
            'callback_url' => FrontendUrl::to((string) config('services.paystack.callback_path')),
            'metadata' => [
                'paymentId' => $payment->id,
                'invoiceId' => $invoice->id,
                'invoiceCode' => $invoice->code,
                'tenantId' => $invoice->tenantId,
                'saveCard' => $saveCard,
            ],
        ]);

        if (! $response->ok() || ! $response->json('status')) {
            $payment->update(['status' => 'failed', 'gatewayStatus' => 'init_failed', 'rejectionReason' => $response->json('message') ?? 'Could not start checkout.']);
            Log::error('Paystack initialize failed', ['reference' => $reference, 'body' => $response->body()]);
            throw new RuntimeException($response->json('message') ?? 'Could not start the payment.');
        }

        $payment->update(['gatewayStatus' => 'pending']);

        return [
            'authorizationUrl' => (string) $response->json('data.authorization_url'),
            'reference' => $reference,
            'payment' => $payment->refresh(),
        ];
    }

    /**
     * Start a hosted checkout that tops up a prepaid meter: a payment with no invoice, which credits the meter when Paystack confirms it
     * (the browser's return and the webhook both end in verify(), which settles it once). Only the tenant who holds the meter's unit
     * may pay for it; money goes to the customer's own Paystack account like rent.
     *
     * @return array{authorizationUrl:string,reference:string,payment:Payment}
     */
    public function initializeTopUp(User $user, string $meterId, int $amount): array
    {
        abort_unless($this->configured(), 503, 'Online payments are not configured.');
        abort_unless($amount >= MeterCreditService::MIN_ONLINE_TOPUP && $amount <= MeterCreditService::MAX_TOPUP, 422,
            'A top-up must be between ₦'.number_format(MeterCreditService::MIN_ONLINE_TOPUP).' and ₦'.number_format(MeterCreditService::MAX_TOPUP).'.');

        $meter = Meter::query()->find($meterId);
        abort_unless($meter && $meter->unitId, 404, 'There is no meter to top up.');

        $today = now()->toDateString();
        $lease = Lease::query()->where('unitId', $meter->unitId)->whereIn('status', LeaseService::CURRENT)
            ->where('startDate', '<=', $today)->where('endDate', '>=', $today)->orderByDesc('startDate')->first();
        abort_unless($lease && in_array($lease->tenantId, $user->tenantRecordIds(), true), 403, 'You can only top up the meter of the unit you rent.');
        abort_unless((float) $meter->ratePerUnit > 0, 422, 'This meter has no rate yet, so credit cannot be turned into units. Please ask your property manager.');

        $tenant = Tenant::query()->find($lease->tenantId);
        $email = $tenant?->email ?: $user->email;
        $reference = 'PSK-'.Str::upper(Str::random(18));

        $id = 'pay_'.Str::lower(Str::random(12));
        $payment = Payment::query()->create([
            'id' => $id, 'code' => 'PAY-'.Str::upper(substr($id, -5)),
            'invoiceId' => null, 'meterId' => $meter->id, 'leaseId' => $lease->id, 'unitId' => $meter->unitId, 'propertyId' => $meter->propertyId, 'tenantId' => $lease->tenantId,
            'type' => MeterCreditService::PAYMENT_TYPE, 'method' => 'online', 'amount' => $amount, 'paymentDate' => $today, 'reference' => $reference,
            'payerName' => $tenant?->name ?? $user->name, 'description' => "Online credit for {$meter->type} meter {$meter->meterNumber}",
            'status' => 'initiated', 'submittedAt' => now()->toIso8601String(), 'gateway' => 'paystack', 'gatewayReference' => $reference,
        ]);

        try {
            $response = $this->api()->post('/transaction/initialize', [
                'email' => $email, 'amount' => $amount * 100, 'currency' => 'NGN', 'reference' => $reference,
                'callback_url' => FrontendUrl::to((string) config('services.paystack.callback_path')),
                'metadata' => ['paymentId' => $payment->id, 'meterId' => $meter->id, 'meterNumber' => $meter->meterNumber, 'tenantId' => $lease->tenantId],
            ]);
        } catch (\Throwable $e) {
            // Paystack could not be reached: say so on the payment rather than leave it looking as if a checkout is open.
            $payment->update(['status' => 'failed', 'gatewayStatus' => 'init_failed', 'rejectionReason' => 'Could not reach Paystack.']);
            Log::error('Paystack top-up initialize unreachable', ['reference' => $reference, 'error' => $e->getMessage()]);
            throw new RuntimeException('Could not reach Paystack.', 0, $e);
        }

        if (! $response->ok() || ! $response->json('status')) {
            $payment->update(['status' => 'failed', 'gatewayStatus' => 'init_failed', 'rejectionReason' => $response->json('message') ?? 'Could not start checkout.']);
            Log::error('Paystack top-up initialize failed', ['reference' => $reference, 'body' => $response->body()]);
            throw new RuntimeException($response->json('message') ?? 'Could not start the payment.');
        }

        $payment->update(['gatewayStatus' => 'pending']);

        return ['authorizationUrl' => (string) $response->json('data.authorization_url'), 'reference' => $reference, 'payment' => $payment->refresh()];
    }

    /**
     * Confirm a transaction with Paystack and settle it. Idempotent: safe to
     * call from both the browser callback and the webhook.
     */
    public function verify(string $reference, ?User $actor = null): Payment
    {
        abort_unless($this->configured(), 503, 'Online payments are not configured.');

        /** @var Payment $payment */
        $payment = Payment::query()
            ->where('gateway', 'paystack')
            ->where('gatewayReference', $reference)
            ->firstOrFail();

        if ($payment->status === 'approved') {
            return $payment;
        }

        $response = $this->api()->get("/transaction/verify/{$reference}");
        $data = $response->json('data') ?? [];
        $gwStatus = $data['status'] ?? 'unknown';

        $payment->fill([
            'gatewayStatus' => $gwStatus,
            'channel' => $data['channel'] ?? null,
            'feesAmount' => isset($data['fees']) ? (int) round($data['fees'] / 100) : null,
            'paidAt' => $data['paid_at'] ?? null,
        ]);

        if (! $response->ok() || ! $response->json('status') || $gwStatus !== 'success') {
            $payment->status = in_array($gwStatus, ['failed', 'abandoned', 'reversed'], true) ? 'failed' : $payment->status;
            $payment->rejectionReason = $data['gateway_response'] ?? 'Payment was not completed.';
            $payment->save();

            if ($payment->status === 'failed') {
                $this->notifications->push([
                    'kind' => 'payment', 'title' => 'Online payment failed',
                    'body' => "Payment {$payment->code} did not go through: {$payment->rejectionReason}",
                    'forUserId' => $payment->tenantId, 'link' => '/portal/pay',
                ]);
            }

            return $payment->refresh();
        }

        // The tenant ticked "save this card for auto-debit": keep Paystack's reusable token (never the card).
        // (Not while Auto-debit is turned off: no card is kept for a feature that is not running.)
        if ($payment->saveCard && app(Modules::class)->enabled('auto-debit')) {
            try {
                app(AutoDebitService::class)->captureFromTransaction((string) $payment->tenantId, $data);
            } catch (\Throwable $e) {
                Log::warning('Auto-debit: could not save card', ['reference' => $reference, 'error' => $e->getMessage()]);
            }
        }

        // Amount guard — never credit more than was actually paid.
        $paidNaira = (int) round(((int) ($data['amount'] ?? 0)) / 100);
        if ($paidNaira > 0 && $paidNaira < $payment->amount) {
            $payment->amount = $paidNaira;
        }
        $payment->paymentDate = isset($data['paid_at']) ? substr((string) $data['paid_at'], 0, 10) : now()->toDateString();
        $payment->save();

        return $this->payments->settle($payment, $actor, 'Verified via Paystack ('.$reference.').');
    }

    /**
     * Process a Paystack webhook. Throws on a bad signature so the caller can
     * return 401; otherwise handles `charge.success` and returns quietly.
     */
    /**
     * Handle a Paystack webhook.
     *
     * With a `$token` it is a customer's own webhook (the URL they give Paystack carries it), verified with that customer's secret
     * key and only ever concerning that customer's rent. Without one it is the platform account's: verified with the platform's key,
     * it settles subscription payments, and rent only for a customer that is still using the platform's keys from before customers had
     * their own. Rent for anyone else is refused here, because it belongs on their own webhook.
     */
    public function handleWebhook(string $rawBody, ?string $signature, ?string $token = null): void
    {
        $tenancy = app(Tenancy::class);
        $customer = null;

        if ($token !== null) {
            $customer = $tenancy->withoutScope(fn () => Organization::query()->where('paystackWebhookToken', $token)->first());
            abort_if($customer === null || ! $customer->hasPaystack(), 404);
            $secret = (string) $customer->paystackSecretKey;
        } else {
            $secret = (string) config('services.paystack.secret_key');
        }

        $expected = hash_hmac('sha512', $rawBody, $secret);
        abort_unless($secret !== '' && $signature && hash_equals($expected, $signature), 401, 'Invalid signature.');

        $event = json_decode($rawBody, true) ?: [];
        if (($event['event'] ?? null) !== 'charge.success') {
            return;
        }

        $reference = $event['data']['reference'] ?? null;
        if (! $reference) {
            return;
        }

        $billing = SubscriptionService::isBillingReference($reference);

        // A customer's own account never carries our subscription charges, and the platform's carries rent only by the old arrangement.
        if ($customer && $billing) {
            Log::info('Paystack webhook: a subscription reference arrived on a customer webhook, ignored', ['reference' => $reference]);

            return;
        }

        // Nobody is signed in on a webhook. The reference says whose payment it is; act for that organization only.
        $organizationId = $customer?->id ?? $tenancy->withoutScope(fn () => match (true) {
            AutoDebitService::isSetupReference($reference) => AutoDebitSetup::query()->where('reference', $reference)->value('organizationId'),
            $billing => BillingCharge::query()->where('reference', $reference)->value('organizationId'),
            default => Payment::query()->where('gatewayReference', $reference)->value('organizationId'),
        });

        if (! $organizationId) {
            Log::info('Paystack webhook: unknown reference', ['reference' => $reference]);

            return;
        }

        if (! $customer && ! $billing) {
            $owner = Organization::query()->find($organizationId);
            if (! $owner?->usesPlatformPaystackKeys()) {
                Log::warning('Paystack webhook: rent for a customer with its own Paystack keys arrived on the platform webhook, ignored', ['reference' => $reference, 'organization' => $organizationId]);

                return;
            }
        }

        try {
            $tenancy->run($organizationId, function () use ($reference, $billing) {
                if (AutoDebitService::isSetupReference($reference)) {
                    app(AutoDebitService::class)->completeSetup($reference);

                    return;
                }

                // The customer's own subscription payment to us, not a tenant's rent.
                if ($billing) {
                    app(SubscriptionService::class)->complete($reference);

                    return;
                }

                $this->verify($reference);
            });
        } catch (\Throwable $e) {
            // Unknown reference (e.g. a transaction started elsewhere) — log, don't fail the webhook.
            Log::info('Paystack webhook: could not settle', ['reference' => $reference, 'error' => $e->getMessage()]);
        }
    }

    // ---- Primitives used by auto-debit ------------------------------------------

    /**
     * Start a hosted checkout that isn't tied to an invoice (used for the card-setup charge).
     *
     * @param  array<string,mixed>  $metadata
     * @param  array<int,string>|null  $channels
     * @return array{ok:bool,authorizationUrl:?string,message:?string}
     */
    public function startTransaction(string $email, int $amountKobo, string $reference, array $metadata = [], ?array $channels = null, ?string $callbackPath = null): array
    {
        abort_unless($this->configured(), 503, 'Online payments are not configured.');

        $response = $this->api()->post('/transaction/initialize', array_filter([
            'email' => $email,
            'amount' => $amountKobo,
            'currency' => 'NGN',
            'reference' => $reference,
            'callback_url' => FrontendUrl::to($callbackPath ?? (string) config('services.paystack.callback_path')),
            'channels' => $channels,
            'metadata' => $metadata,
        ], fn ($v) => $v !== null));

        $ok = $response->ok() && $response->json('status');

        return [
            'ok' => (bool) $ok,
            'authorizationUrl' => $ok ? (string) $response->json('data.authorization_url') : null,
            'message' => $response->json('message'),
        ];
    }

    /** The raw Paystack transaction (verify endpoint), or null when Paystack can't be reached / doesn't know it. */
    public function fetchTransaction(string $reference): ?array
    {
        $response = $this->api()->get("/transaction/verify/{$reference}");

        return $response->ok() && $response->json('status') ? ($response->json('data') ?? []) : null;
    }

    /**
     * Charge a saved card (authorization) without the customer present.
     *
     * Returns the gateway status ('success' | 'failed' | 'pending' | …). A transport failure
     * (timeout, DNS) is reported as 'unknown' — NOT 'failed' — because the charge may have
     * gone through; the caller must reconcile by verifying the reference later.
     *
     * @param  array<string,mixed>  $metadata
     * @return array{status:string,message:?string,httpOk:bool,data:array<string,mixed>}
     */
    public function chargeAuthorization(string $email, int $amountKobo, string $authorizationCode, string $reference, array $metadata = []): array
    {
        abort_unless($this->configured(), 503, 'Online payments are not configured.');

        try {
            $response = $this->api()->post('/transaction/charge_authorization', [
                'email' => $email,
                'amount' => $amountKobo,
                'currency' => 'NGN',
                'authorization_code' => $authorizationCode,
                'reference' => $reference,
                'metadata' => $metadata,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Paystack charge_authorization: no response', ['reference' => $reference, 'error' => $e->getMessage()]);

            return ['status' => 'unknown', 'message' => 'No response from Paystack.', 'httpOk' => false, 'data' => []];
        }

        $data = $response->json('data') ?? [];

        if (! $response->ok() || ! $response->json('status')) {
            return ['status' => 'failed', 'message' => $response->json('message') ?? 'The charge was declined.', 'httpOk' => false, 'data' => $data];
        }

        return [
            'status' => (string) ($data['status'] ?? 'unknown'),
            'message' => $data['gateway_response'] ?? $response->json('message'),
            'httpOk' => true,
            'data' => $data,
        ];
    }

    /** Best-effort full refund of a transaction. Returns whether Paystack accepted the request. */
    public function refund(string $reference): bool
    {
        try {
            $response = $this->api()->post('/refund', ['transaction' => $reference]);

            return $response->ok() && (bool) $response->json('status');
        } catch (\Throwable $e) {
            Log::warning('Paystack refund failed', ['reference' => $reference, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Best-effort: tell Paystack a saved card may no longer be charged. */
    public function deactivateAuthorization(string $authorizationCode): void
    {
        try {
            $this->api()->post('/customer/deactivate_authorization', ['authorization_code' => $authorizationCode]);
        } catch (\Throwable $e) {
            Log::warning('Paystack deactivate_authorization failed', ['error' => $e->getMessage()]);
        }
    }
}
