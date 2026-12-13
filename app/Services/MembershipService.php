<?php

namespace App\Services;

use App\Mail\PropertyInvitationMail;
use App\Models\Lease;
use App\Models\Property;
use App\Models\PropertyMember;
use App\Models\Tenant;
use App\Models\User;
use App\Support\FrontendUrl;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Property team membership + the invitation lifecycle.
 *
 * An owner (or manager) of a property invites an email address with a role.
 * The invitee — once registered with that email — sees the pending invite and
 * accepts it; only then does PropertyScope grant them the property. Declining
 * or being revoked removes the access.
 */
class MembershipService
{
    /** Family members one tenant may have at once, counting those still to answer. */
    public const MAX_HOUSEHOLD = 5;

    public const RELATIONS = ['spouse', 'partner', 'child', 'parent', 'sibling', 'relative', 'other'];

    private const ROLES = ['owner', 'manager', 'agent', 'finance', 'maintenance', 'tenant'];

    public function __construct(
        private AuditService $audit,
        private NotificationService $notifications,
    ) {}

    // ---- Owner/manager side ------------------------------------------------

    public function membersOf(User $actor, string $propertyId): array
    {
        $property = Property::query()->findOrFail($propertyId);
        $this->assertCanManageTeam($actor, $property);

        return PropertyMember::query()
            ->where('propertyId', $propertyId)
            ->orderByRaw("case status when 'active' then 0 when 'invited' then 1 else 2 end")
            ->get()
            ->map(fn (PropertyMember $m) => $this->present($m))
            ->all();
    }

    public function invite(User $actor, string $propertyId, string $email, string $role): PropertyMember
    {
        $property = Property::query()->findOrFail($propertyId);
        $this->assertCanManageTeam($actor, $property);

        $email = Str::lower(trim($email));
        abort_unless(in_array($role, self::ROLES, true), 422, 'Unknown role.');
        $this->assertCanChangeOwners($actor, $property, $role);

        $existing = PropertyMember::query()
            ->where('propertyId', $propertyId)
            ->where('email', $email)
            ->where('role', $role)
            ->first();

        if ($existing && in_array($existing->status, ['invited', 'active'], true)) {
            throw ValidationException::withMessages(['email' => ["That address already has a {$role} invitation on this property."]]);
        }

        // An account belongs to one organization. An address that already has one somewhere else cannot be pulled into this
        // one: the invitation could never be accepted, and it would be mail to a stranger's inbox.
        $elsewhere = app(Tenancy::class)->withoutScope(fn () => User::query()
            ->whereRaw('lower(email) = ?', [$email])->where('organizationId', '!=', $actor->organizationId)->exists());
        if ($elsewhere) {
            throw ValidationException::withMessages(['email' => ['That address cannot be invited. Ask them to use a different email address.']]);
        }

        $invitee = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        $member = $existing ?? new PropertyMember(['id' => 'mem_'.Str::lower(Str::random(12))]);
        $member->forceFill([
            'propertyId' => $propertyId,
            'email' => $email,
            'role' => $role,
            'status' => 'invited',
            'userId' => $invitee?->id,
            'tenantId' => null,
            'invitedById' => $actor->id,
            'invitedAt' => now()->toIso8601String(),
            'respondedAt' => null,
        ])->save();

        $this->audit->record($actor, 'create', 'PropertyMember', $member->id, "Invited {$email} as {$role} to {$property->name}");

        // An unverified account must not learn the property, inviter or role: it only gets the email.
        if ($invitee?->hasVerifiedEmail()) {
            $this->notifications->push([
                'kind' => 'system',
                'title' => 'Property invitation',
                'body' => "{$actor->name} invited you to {$property->name} as {$role}.",
                'forUserId' => $invitee->id,
                'link' => '/invitations',
            ]);
        }

        Mail::to($email)->queue(new PropertyInvitationMail([
            'email' => $email,
            'propertyName' => $property->name,
            'role' => $role,
            'inviterName' => $actor->name,
            'acceptUrl' => FrontendUrl::to('/invitations'),
        ]));

        return $member->refresh();
    }

    public function revoke(User $actor, string $propertyId, string $memberId): void
    {
        $property = Property::query()->findOrFail($propertyId);
        $this->assertCanManageTeam($actor, $property);

        /** @var PropertyMember $member */
        $member = PropertyMember::query()->where('propertyId', $propertyId)->findOrFail($memberId);
        $this->assertCanChangeOwners($actor, $property, $member->role);

        if ($member->role === 'owner' && $member->status === 'active') {
            $owners = PropertyMember::query()
                ->where('propertyId', $propertyId)->where('role', 'owner')->where('status', 'active')->count();
            abort_if($owners <= 1, 422, 'A property must keep at least one owner.');
        }

        $member->forceFill(['status' => 'revoked', 'respondedAt' => now()->toIso8601String()])->save();
        $member->user?->recomputeRole();

        $this->audit->record($actor, 'delete', 'PropertyMember', $member->id, "Removed {$member->email} ({$member->role}) from {$property->name}");
    }

    // ---- Invitee side ---------------------------------------------------

    /**
     * @return array<int,array<string,mixed>> pending invitations for this user — none until their email is verified,
     *                                        since an invitation is addressed to an email, not to an account
     */
    public function pendingFor(User $user): array
    {
        if (! $user->hasVerifiedEmail()) {
            return [];
        }

        return $this->query($user)->where('status', 'invited')->get()
            ->map(fn (PropertyMember $m) => $this->present($m))->all();
    }

    /** @return array<int,array<string,mixed>> every membership row touching this user */
    public function allFor(User $user): array
    {
        return $this->query($user)
            ->when(! $user->hasVerifiedEmail(), fn ($q) => $q->where('status', '!=', 'invited'))
            ->get()->map(fn (PropertyMember $m) => $this->present($m))->all();
    }

    public function accept(User $user, string $memberId): PropertyMember
    {
        $this->assertVerified($user);
        $member = $this->locateForUser($user, $memberId);
        abort_unless($member->status === 'invited', 422, 'This invitation is no longer pending.');

        $tenantId = $member->tenantId;
        if ($member->role === 'tenant' && ! $tenantId && ! $member->household) {
            $tenantId = $this->ensureTenantRecord($user, $member->propertyId);
        }

        $member->forceFill([
            'userId' => $user->id,
            'status' => 'active',
            'tenantId' => $tenantId,
            'respondedAt' => now()->toIso8601String(),
        ])->save();

        // Link the account to its tenant record so the portal resolves it.
        // Link the account to the tenant record the portal shows. For a family member that is the tenant's own record, shared.
        if ($member->role === 'tenant' && $tenantId && ! $user->tenantId) {
            $user->forceFill(['tenantId' => $tenantId])->save();
        }

        $user->recomputeRole();

        $property = Property::query()->find($member->propertyId);
        $this->audit->record($user, 'edit', 'PropertyMember', $member->id, "Accepted {$member->role} role on {$property?->name}");

        if ($member->invitedById) {
            $this->notifications->push([
                'kind' => 'system',
                'title' => 'Invitation accepted',
                'body' => $member->household
                    ? "{$user->name} joined your household at {$property?->name}."
                    : "{$user->name} joined {$property?->name} as {$member->role}.",
                'forUserId' => $member->invitedById,
                'link' => $member->household ? '/portal/household' : "/properties/{$member->propertyId}",
            ]);
        }

        if ($member->household) {
            $this->tellManagers($member, 'Household member joined', "{$user->name} now has access to ".$this->tenantName($member).'\'s unit at '.($property?->name ?? 'the property').'.');
        }

        return $member->refresh();
    }

    public function decline(User $user, string $memberId): PropertyMember
    {
        $this->assertVerified($user);
        $member = $this->locateForUser($user, $memberId);
        abort_unless($member->status === 'invited', 422, 'This invitation is no longer pending.');

        $member->forceFill([
            'userId' => $user->id,
            'status' => 'declined',
            'respondedAt' => now()->toIso8601String(),
        ])->save();

        $this->audit->record($user, 'edit', 'PropertyMember', $member->id, 'Declined a property invitation');

        if ($member->invitedById) {
            $property = Property::query()->find($member->propertyId);
            $this->notifications->push([
                'kind' => 'system',
                'title' => 'Invitation declined',
                'body' => "{$user->name} declined the {$member->role} invitation to {$property?->name}.",
                'forUserId' => $member->invitedById,
                'link' => "/properties/{$member->propertyId}",
            ]);
        }

        return $member->refresh();
    }

    // ---- A tenant's household -----------------------------------------------------------

    /** The family members a tenant has invited (and those who joined), newest first. */
    public function householdOf(User $tenant): array
    {
        $ids = $this->tenantRecords($tenant);

        return PropertyMember::query()->whereIn('tenantId', $ids ?: ['__none__'])->where('household', true)
            ->whereIn('status', ['invited', 'active'])->orderByDesc('invitedAt')->get()
            ->map(fn (PropertyMember $m) => $this->present($m))->all();
    }

    /**
     * A tenant invites someone to share their home: once accepted they see what the tenant sees (the lease, bills, meters, notices),
     * can pay and top up, raise and follow maintenance and message the manager, but cannot change how the tenant's money is taken or
     * invite anyone else. Limited to MAX_HOUSEHOLD people; the manager is told when one joins.
     */
    public function inviteHousehold(User $tenant, string $email, string $relation, ?string $leaseId = null): PropertyMember
    {
        abort_if($tenant->isHouseholdOnly(), 403, 'Only the tenant can invite people to the household.');
        $tenantIds = $this->tenantRecords($tenant);
        abort_if($tenantIds === [], 403, 'Only a tenant can invite people to a household.');
        abort_unless(in_array($relation, self::RELATIONS, true), 422, 'Say how they are related to you.');

        $lease = $this->currentLease($tenantIds, $leaseId);
        $property = Property::query()->findOrFail($lease->propertyId);

        $email = Str::lower(trim($email));
        abort_if($email === Str::lower($tenant->email), 422, 'That is your own email address.');

        $held = PropertyMember::query()->where('tenantId', $lease->tenantId)->where('household', true)->whereIn('status', ['invited', 'active']);
        abort_if((clone $held)->count() >= self::MAX_HOUSEHOLD, 422, 'You can have up to '.self::MAX_HOUSEHOLD.' people in your household. Remove someone first.');
        if ((clone $held)->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => ['That address is already in your household.']]);
        }

        // Same rule as any invitation: an address that already belongs to another customer cannot be pulled in.
        $elsewhere = app(Tenancy::class)->withoutScope(fn () => User::query()
            ->whereRaw('lower(email) = ?', [$email])->where('organizationId', '!=', $tenant->organizationId)->exists());
        if ($elsewhere) {
            throw ValidationException::withMessages(['email' => ['That address cannot be invited. Ask them to use a different email address.']]);
        }
        // Someone who is already the tenant, or staff, of this property has a place here already.
        $invitee = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        $already = PropertyMember::query()->where('propertyId', $property->id)->where('email', $email)->where('role', 'tenant')->whereIn('status', ['invited', 'active'])->first();
        if ($already || ($invitee && in_array($lease->tenantId, $invitee->tenantRecordIds(), true))) {
            throw ValidationException::withMessages(['email' => ['That address already has access to this tenancy.']]);
        }

        $member = PropertyMember::query()->where('propertyId', $property->id)->where('email', $email)->where('role', 'tenant')->first()
            ?? new PropertyMember(['id' => 'mem_'.Str::lower(Str::random(12))]);
        $member->forceFill([
            'propertyId' => $property->id, 'email' => $email, 'role' => 'tenant', 'status' => 'invited', 'userId' => $invitee?->id,
            'tenantId' => $lease->tenantId, 'household' => true, 'relation' => $relation, 'invitedById' => $tenant->id,
            'invitedAt' => now()->toIso8601String(), 'respondedAt' => null,
        ])->save();

        $this->audit->record($tenant, 'create', 'PropertyMember', $member->id, "Invited {$email} to the household of {$this->tenantName($member)} ({$relation})");

        if ($invitee?->hasVerifiedEmail()) {
            $this->notifications->push([
                'kind' => 'system', 'title' => 'Household invitation', 'body' => "{$tenant->name} invited you to share their home at {$property->name}.",
                'forUserId' => $invitee->id, 'link' => '/invitations',
            ]);
        }

        Mail::to($email)->queue(new PropertyInvitationMail([
            'email' => $email, 'propertyName' => $property->name, 'role' => 'household', 'household' => true,
            'inviterName' => $tenant->name, 'acceptUrl' => FrontendUrl::to('/invitations'),
        ]));

        return $member->refresh();
    }

    /** A tenant takes someone out of their household (or withdraws an invitation not yet answered). */
    public function removeHousehold(User $tenant, string $memberId): void
    {
        abort_if($tenant->isHouseholdOnly(), 403, 'Only the tenant can change the household.');

        /** @var PropertyMember $member */
        $member = PropertyMember::query()->where('household', true)->whereIn('tenantId', $this->tenantRecords($tenant) ?: ['__none__'])->findOrFail($memberId);
        $this->revokeRow($member, $tenant, "Removed {$member->email} from the household of {$this->tenantName($member)}");
    }

    /** A family member can always leave. */
    public function leaveHousehold(User $user, string $memberId): void
    {
        /** @var PropertyMember $member */
        $member = PropertyMember::query()->where('household', true)->where('userId', $user->id)->findOrFail($memberId);
        $this->revokeRow($member, $user, "{$member->email} left the household of {$this->tenantName($member)}");
    }

    private function revokeRow(PropertyMember $member, User $actor, string $summary): void
    {
        $wasActive = $member->status === 'active';
        $member->forceFill(['status' => 'revoked', 'respondedAt' => now()->toIso8601String()])->save();
        $leaver = $member->user;
        $leaver?->recomputeRole();
        // Their portal followed this link: take it away unless they hold that tenancy some other way.
        if ($leaver && $leaver->tenantId === $member->tenantId
            && ! PropertyMember::query()->where('userId', $leaver->id)->where('tenantId', $member->tenantId)->where('status', 'active')->exists()) {
            $leaver->forceFill(['tenantId' => null])->save();
        }
        $this->audit->record($actor, 'delete', 'PropertyMember', $member->id, $summary);

        // Managers heard when this person joined, so they hear when access ends. An unanswered invitation never gave any.
        if ($wasActive) {
            $who = $leaver?->name ?? $member->email;
            $how = $actor->id === $member->userId ? 'left' : 'was removed from';
            $this->tellManagers($member, 'Household member removed', "{$who} {$how} ".$this->tenantName($member).'\'s household at '.(Property::query()->whereKey($member->propertyId)->value('name') ?? 'the property').'.');
        }
    }

    /** @return array<int,string> the tenant records this person is the tenant of (never one they only belong to as family) */
    private function tenantRecords(User $user): array
    {
        $own = PropertyMember::query()->where('userId', $user->id)->where('role', 'tenant')->where('status', 'active')->where('household', false)->whereNotNull('tenantId')->pluck('tenantId')->all();
        // The linked record counts unless it is only theirs as family.
        $asFamily = PropertyMember::query()->where('userId', $user->id)->where('household', true)->where('status', 'active')->pluck('tenantId')->all();
        if ($user->tenantId && ! in_array($user->tenantId, $asFamily, true)) {
            $own[] = $user->tenantId;
        }

        return array_values(array_unique($own));
    }

    /** The lease the invitation is for: the one named, else the tenant's only current one. */
    private function currentLease(array $tenantIds, ?string $leaseId): Lease
    {
        $today = now()->toDateString();
        $leases = Lease::query()->whereIn('tenantId', $tenantIds)->whereIn('status', LeaseService::CURRENT)
            ->where('startDate', '<=', $today)->where('endDate', '>=', $today)
            ->when($leaseId, fn ($q) => $q->whereKey($leaseId))->get();

        abort_if($leases->isEmpty(), 422, 'You need a current tenancy to invite someone.');
        abort_if($leases->count() > 1, 422, 'You have more than one tenancy: say which one this is for.');

        return $leases->first();
    }

    private function tenantName(PropertyMember $member): string
    {
        return (string) (Tenant::query()->whereKey($member->tenantId)->value('name') ?? 'the tenant');
    }

    private function tellManagers(PropertyMember $member, string $title, string $body): void
    {
        // Only the people running this property: a role-addressed notice would reach every manager in the organization.
        $team = PropertyMember::query()->where('propertyId', $member->propertyId)->whereIn('role', ['owner', 'manager'])
            ->where('status', 'active')->whereNotNull('userId')->pluck('userId')->unique();

        foreach ($team as $userId) {
            $this->notifications->push([
                'kind' => 'system', 'title' => $title, 'body' => $body, 'forUserId' => $userId, 'link' => "/properties/{$member->propertyId}",
            ]);
        }
    }

    // ---- Internals ----------------------------------------------------

    /**
     * Set (or clear) the payout bank details on one of the user's own staff
     * memberships. Tenants have no payout, so tenant rows are rejected.
     */
    public function setBankDetails(User $user, string $memberId, array $bank): PropertyMember
    {
        $member = $this->locateForUser($user, $memberId);

        abort_if($member->role === 'tenant', 422, 'Tenants do not receive payouts.');
        abort_unless($member->status === 'active', 422, 'Accept the invitation before adding payout details.');

        $member->forceFill([
            'bankName' => $bank['bankName'] ?? null,
            'bankAccountName' => $bank['bankAccountName'] ?? null,
            'bankAccountNumber' => $bank['bankAccountNumber'] ?? null,
            'bankCode' => $bank['bankCode'] ?? null,
        ])->save();

        $this->audit->record($user, 'edit', 'PropertyMember', $member->id, 'Updated payout bank details');

        return $member->refresh();
    }

    public function presentOne(PropertyMember $m): array
    {
        return $this->present($m);
    }

    /**
     * Rows that belong to this user. The email match only applies once the address is verified: until then anyone
     * could register an address they do not own and be handed its invitations.
     */
    private function query(User $user)
    {
        return PropertyMember::query()->where(function ($q) use ($user) {
            $q->where('userId', $user->id);
            if ($user->hasVerifiedEmail()) {
                $q->orWhereRaw('lower(email) = ?', [Str::lower($user->email)]);
            }
        });
    }

    private function assertVerified(User $user): void
    {
        abort_unless($user->hasVerifiedEmail(), 403, 'Confirm your email address before responding to an invitation.');
    }

    private function locateForUser(User $user, string $memberId): PropertyMember
    {
        return $this->query($user)->findOrFail($memberId);
    }

    /** Ownership is only granted or taken away by an owner of the property or an admin — a manager can run the team, not hand out the keys. */
    private function assertCanChangeOwners(User $actor, Property $property, string $role): void
    {
        if ($role !== 'owner' || $actor->isAdmin()) {
            return;
        }

        abort_unless($actor->roleOnProperty($property->id) === 'owner', 403, 'Only an owner of this property can add or remove owners.');
    }

    private function assertCanManageTeam(User $actor, Property $property): void
    {
        if ($actor->isAdmin()) {
            return;
        }

        $role = $actor->roleOnProperty($property->id);
        abort_unless(in_array($role, ['owner', 'manager'], true), 403, 'Only an owner or manager of this property can manage its team.');
    }

    private function ensureTenantRecord(User $user, string $propertyId): string
    {
        $id = 'ten_'.Str::lower(Str::random(12));

        Tenant::query()->create([
            'id' => $id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone ?? '',
            'identityType' => 'Not provided',
            'identityNumber' => '—',
            'emergencyContactName' => '',
            'emergencyContactPhone' => '',
            'ownerId' => Property::query()->where('id', $propertyId)->value('owners')[0]['ownerId'] ?? $user->id,
            'avatarColor' => $user->avatarColor ?? '#64748b',
            'createdAt' => now()->toIso8601String(),
        ]);

        return $id;
    }

    private function present(PropertyMember $m): array
    {
        $property = Property::query()->find($m->propertyId);
        $inviter = $m->invitedById ? User::query()->find($m->invitedById) : null;

        return [
            'id' => $m->id,
            'propertyId' => $m->propertyId,
            'propertyName' => $property?->name,
            'userId' => $m->userId,
            'email' => $m->email,
            'role' => $m->role,
            'status' => $m->status,
            'tenantId' => $m->tenantId,
            'household' => (bool) $m->household,
            'relation' => $m->relation,
            'invitedById' => $m->invitedById,
            'invitedByName' => $inviter?->name,
            'invitedAt' => $m->invitedAt,
            'respondedAt' => $m->respondedAt,
            'bankName' => $m->bankName,
            'bankAccountName' => $m->bankAccountName,
            'bankAccountNumber' => $m->bankAccountNumber,
            'bankCode' => $m->bankCode,
            'hasBankDetails' => filled($m->bankAccountNumber) && filled($m->bankName),
        ];
    }
}
