<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A customer's own Paystack account: the keys rent is collected with. They are checked with Paystack before they are kept, stored
 * encrypted, and never returned: the screen only ever sees the public key, which mode they are in, and the last four characters.
 */
class PaystackConnectionService
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly AutoDebitService $autoDebit,
        private readonly AuditService $audit,
        private readonly Tenancy $tenancy,
    ) {}

    private function organization(): Organization
    {
        return Organization::query()->findOrFail($this->tenancy->require()->id);
    }

    /** @return array<string,mixed> what the screen may know: never the secret key */
    public function describe(): array
    {
        $organization = $this->organization();
        $connected = $organization->hasPaystack();
        $secret = (string) $organization->paystackSecretKey;

        return [
            'connected' => $connected,
            'mode' => $connected ? (str_starts_with($secret, 'sk_live_') ? 'live' : 'test') : null,
            'publicKey' => $connected ? $organization->paystackPublicKey : null,
            'secretHint' => $connected ? 'sk_'.(str_starts_with($secret, 'sk_live_') ? 'live' : 'test').'_••••'.substr($secret, -4) : null,
            // Where Paystack should send this account's webhooks (Paystack → Settings → API Keys & Webhooks).
            'webhookUrl' => $connected && $organization->paystackWebhookToken ? url('/api/v1/webhooks/paystack/'.$organization->paystackWebhookToken) : null,
            'connectedAt' => $connected ? $organization->paystackConnectedAt : null,
        ];
    }

    /** @return array<string,mixed> */
    public function connect(User $actor, string $publicKey, string $secretKey): array
    {
        $publicKey = trim($publicKey);
        $secretKey = trim($secretKey);

        // What is said about a bad key never repeats it.
        if (! preg_match('/^sk_(live|test)_[A-Za-z0-9]{8,}$/', $secretKey, $secret)) {
            throw ValidationException::withMessages(['secretKey' => ['That does not look like a Paystack secret key. It starts with sk_live_ or sk_test_.']]);
        }
        if (! preg_match('/^pk_(live|test)_[A-Za-z0-9]{8,}$/', $publicKey, $public)) {
            throw ValidationException::withMessages(['publicKey' => ['That does not look like a Paystack public key. It starts with pk_live_ or pk_test_.']]);
        }
        if ($secret[1] !== $public[1]) {
            throw ValidationException::withMessages(['publicKey' => ['The public key and the secret key must both be live keys, or both be test keys.']]);
        }

        $probe = $this->paystack->probe($secretKey);
        if (! $probe['ok']) {
            throw ValidationException::withMessages(['secretKey' => [$probe['message']]]);
        }

        $organization = $this->organization();
        $replacing = $organization->hasPaystack() && ! hash_equals((string) $organization->paystackSecretKey, $secretKey);

        // Saved cards are tokens of the old account, which is still the stored one at this moment, so they are revoked with it.
        $turnedOff = $replacing ? $this->autoDebit->cancelEveryMandate('The payment account was changed') : 0;

        DB::transaction(function () use ($organization, $publicKey, $secretKey) {
            $organization->forceFill([
                'paystackPublicKey' => $publicKey,
                'paystackSecretKey' => $secretKey,
                'paystackWebhookToken' => $organization->paystackWebhookToken ?: Str::random(40),
                'paystackConnectedAt' => now()->toIso8601String(),
            ])->save();
        });

        $this->audit->record($actor, 'edit', 'Integration', 'paystack',
            ($replacing ? 'Changed the connected Paystack account' : 'Connected a Paystack account').' ('.$secret[1].' mode)'
            .($turnedOff ? "; {$turnedOff} saved card(s) turned off" : ''));

        return $this->describe();
    }

    /** @return array<string,mixed> */
    public function disconnect(User $actor): array
    {
        $organization = $this->organization();
        abort_unless($organization->hasPaystack(), 409, 'No Paystack account is connected.');

        $turnedOff = $this->autoDebit->cancelEveryMandate('The payment account was disconnected');

        $organization->forceFill([
            'paystackPublicKey' => null, 'paystackSecretKey' => null, 'paystackWebhookToken' => null, 'paystackConnectedAt' => null,
        ])->save();

        $this->audit->record($actor, 'delete', 'Integration', 'paystack', 'Disconnected the Paystack account'.($turnedOff ? "; {$turnedOff} saved card(s) turned off" : ''));

        return $this->describe();
    }
}
