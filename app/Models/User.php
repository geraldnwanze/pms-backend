<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Rbac;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use BelongsToOrganization, HasApiTokens, Notifiable;

    /** Users are found by email to sign in, before any organization is known, so they are not hidden when none is set. */
    public static function organizationScopeIsStrict(): bool
    {
        return false;
    }

    /**
     * Someone who runs the service itself: belongs to no customer, and can reach the platform console and nothing a customer owns.
     * Created only from the command line (`pms:make-operator`); no screen or sign-up can make one.
     */
    public function isPlatformOperator(): bool
    {
        return $this->role === 'operator' && blank($this->organizationId);
    }

    /** A user's own organization id is shown to them (it names their live-notification channels). */
    public function initializeBelongsToOrganization(): void {}

    public function organization()
    {
        return $this->belongsTo(Organization::class, 'organizationId');
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = [
        'password',
        'remember_token',
        'emailVerifyTokenHash',
        'emailVerifyExpiresAt',
        'created_at',
        'updated_at',
    ];

    /**
     * Role precedence — the first one a user holds (via active membership or the
     * admin flag) becomes their denormalised `role` for capability checks and
     * UI labelling. `user` is the base: registered, but not yet on any property.
     */
    public const ROLE_PRECEDENCE = ['superadmin', 'admin', 'owner', 'finance', 'manager', 'agent', 'maintenance', 'tenant', 'user'];

    /** Roles that see and manage the whole platform. A superadmin is an admin who can also switch modules on and off. */
    public const ADMIN_ROLES = ['superadmin', 'admin'];

    /** @var array<int,string> */
    protected $appends = ['emailVerified'];

    /** Whether this account has proven it controls its email address. */
    public function hasVerifiedEmail(): bool
    {
        return filled($this->emailVerifiedAt);
    }

    public function getEmailVerifiedAttribute(): bool
    {
        return $this->hasVerifiedEmail();
    }

    protected function casts(): array
    {
        return [
            'assignedPropertyIds' => 'array',
            'twoFactorEnabled' => 'boolean',
            'password' => 'hashed',
        ];
    }

    // ---- Memberships ---------------------------------------------------------

    public function memberships()
    {
        return $this->hasMany(PropertyMember::class, 'userId');
    }

    /** @return array<int,string> distinct roles from the user's active memberships */
    public function membershipRoles(): array
    {
        return PropertyMember::query()
            ->where('userId', $this->id)
            ->where('status', 'active')
            ->pluck('role')
            ->unique()
            ->values()
            ->all();
    }

    public function roleOnProperty(string $propertyId): ?string
    {
        return PropertyMember::query()
            ->where('userId', $this->id)
            ->where('propertyId', $propertyId)
            ->where('status', 'active')
            ->value('role');
    }

    /** True when the only thing this user is anywhere is a tenant. */
    public function isTenantOnly(): bool
    {
        $roles = $this->membershipRoles();

        return $roles !== [] && $roles === ['tenant'];
    }

    /**
     * True when this person is only ever a family member of a tenant: they act for the tenant's record but are not the tenant, so
     * the things that change how the tenant's money is taken (auto-debit, saved cards) and who else has access are not theirs.
     */
    public function isHouseholdOnly(): bool
    {
        $mine = PropertyMember::query()->where('userId', $this->id)->where('role', 'tenant')->where('status', 'active')->get(['household']);

        return $mine->isNotEmpty() && $mine->every(fn (PropertyMember $m) => $m->household);
    }

    /** Tenant record ids this user represents (active tenant memberships). */
    public function tenantRecordIds(): array
    {
        $ids = PropertyMember::query()
            ->where('userId', $this->id)
            ->where('role', 'tenant')
            ->where('status', 'active')
            ->whereNotNull('tenantId')
            ->pluck('tenantId')
            ->all();

        if ($this->tenantId) {
            $ids[] = $this->tenantId;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Recompute and persist `role` from the admin flag + active memberships.
     * Called whenever a membership is accepted, declined or revoked.
     */
    public function recomputeRole(): string
    {
        // An operator's role is not derived from memberships (they have none): never touched here.
        if ($this->isAdmin() || $this->isPlatformOperator()) {
            return $this->role;
        }

        $held = $this->membershipRoles();

        $resolved = 'user';
        foreach (self::ROLE_PRECEDENCE as $role) {
            if (in_array($role, self::ADMIN_ROLES, true)) {
                continue;
            }
            if (in_array($role, $held, true)) {
                $resolved = $role;
                break;
            }
        }

        if ($this->role !== $resolved) {
            $this->forceFill(['role' => $resolved])->save();
        }

        return $resolved;
    }

    // ---- RBAC helpers ----------------------------------------------------

    public function hasPermission(string $permission): bool
    {
        return Rbac::roleHasPermission($this->role, $permission);
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, self::ADMIN_ROLES, true);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'superadmin';
    }

    public function canApprovePayments(): bool
    {
        return $this->isAdmin() || $this->role === 'finance'
            || in_array('finance', $this->membershipRoles(), true);
    }
}
