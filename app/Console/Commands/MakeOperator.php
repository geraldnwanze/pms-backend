<?php

namespace App\Console\Commands;

use App\Models\PlatformAction;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Creates a platform operator (someone who runs the service and can use the platform console), or, with --revoke, takes the access away.
 * This is the only way to make one: no screen, sign-up or customer can. An operator belongs to no customer, so an email that already
 * belongs to a customer's account cannot be turned into one; use a separate address.
 */
class MakeOperator extends Command
{
    protected $signature = 'pms:make-operator
        {email : The operator\'s email address}
        {--name= : Their name, for a new account}
        {--password= : A password of at least 12 characters (it is visible in your shell history; leave it out to be asked)}
        {--revoke : Take operator access away from this account instead}';

    protected $description = 'Create a platform operator, or revoke one (--revoke)';

    public function handle(Tenancy $tenancy): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:180']])->fails()) {
            $this->error("\"{$email}\" is not a valid email address.");

            return self::FAILURE;
        }

        $user = $tenancy->withoutScope(fn () => User::query()->where('email', $email)->first());

        if ($user && ! $user->isPlatformOperator() && $user->role !== 'operator') {
            $this->error("{$email} belongs to a customer's account, which cannot also be an operator. Use a separate address.");

            return self::FAILURE;
        }

        return $this->option('revoke') ? $this->revoke($user, $email) : $this->createOrRestore($user, $email);
    }

    private function revoke(?User $user, string $email): int
    {
        if (! $user) {
            $this->error("{$email} is not an operator.");

            return self::FAILURE;
        }

        $user->forceFill(['status' => 'inactive'])->save();
        $user->tokens()->delete();                                          // signed out everywhere, now
        $this->log("Revoked operator access for {$user->email}");

        $this->info("{$user->email} is no longer an operator and has been signed out.");

        return self::SUCCESS;
    }

    private function createOrRestore(?User $user, string $email): int
    {
        $name = trim((string) ($this->option('name') ?? ''));
        if ($name === '' && ! $user && $this->input->isInteractive()) {
            $name = trim((string) $this->ask('Name'));
        }

        $password = (string) ($this->option('password') ?? '');
        if ($password === '' && $this->input->isInteractive()) {
            $password = (string) $this->secret('Password (at least 12 characters)');
            if ($password !== (string) $this->secret('Confirm the password')) {
                $this->error('The passwords do not match.');

                return self::FAILURE;
            }
        }

        $rules = ['password' => $user ? ['nullable', 'string', 'min:12'] : ['required', 'string', 'min:12']] + ($user ? [] : ['name' => ['required', 'string', 'max:120']]);
        $check = Validator::make(['name' => $name, 'password' => $password], $rules);
        if ($check->fails()) {
            foreach ($check->errors()->all() as $message) {
                $this->error($message);
            }
            $this->line('A new operator needs --name and a --password of at least 12 characters (or run this interactively to be asked).');

            return self::FAILURE;
        }

        if ($user) {
            $user->forceFill(['status' => 'active'] + ($password !== '' ? ['password' => Hash::make($password)] : []))->save();
            $this->log("Restored operator access for {$user->email}".($password !== '' ? ' with a new password' : ''));
            $this->info("{$user->email} is an operator again.");

            return self::SUCCESS;
        }

        // Made outside any customer, whatever the process happens to be acting for.
        $user = app(Tenancy::class)->run(null, fn () => User::query()->create([
            'id' => 'opr_'.Str::lower(Str::random(12)),
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'operator',
            'avatarColor' => '#334155',
            'twoFactorEnabled' => false,
            'status' => 'active',
            // Whoever runs this command runs the server; there is no inbox to confirm from.
            'emailVerifiedAt' => now()->toIso8601String(),
        ]));
        $this->log("Created operator {$user->email}");

        $this->info("Created operator {$user->email}. They sign in as usual and land in the platform console.");

        return self::SUCCESS;
    }

    private function log(string $summary): void
    {
        PlatformAction::query()->create([
            'id' => 'pla_'.Str::lower(Str::random(12)), 'operatorId' => null, 'operatorName' => 'Command line',
            'organizationId' => null, 'organizationName' => null, 'action' => 'operator-access', 'summary' => $summary, 'createdAt' => now()->toIso8601String(),
        ]);
    }
}
