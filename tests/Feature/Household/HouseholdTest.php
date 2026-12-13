<?php

namespace Tests\Feature\Household;

use App\Mail\PropertyInvitationMail;
use App\Models\AuditLog;
use App\Models\Lease;
use App\Models\Notification;
use App\Models\PropertyMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\AutoDebit\AutoDebitTestCase;
use Tests\Support\World;

/** A tenant invites family to share their home: they act for the tenant's record, without the money setup, up to five of them. */
class HouseholdTest extends AutoDebitTestCase
{
    private function invite(string $email = 'mum@family.test', string $relation = 'parent', ?User $as = null)
    {
        return $this->as($as ?? $this->w->tenantUser)->postJson('/api/v1/household/invitations', ['email' => $email, 'relation' => $relation]);
    }

    /** A family member who has accepted: returns their account. */
    private function member(string $email = 'mum@family.test'): User
    {
        $user = World::user('user', $email);
        $id = $this->invite($email)->assertCreated()->json('data.id');
        $this->as($user)->postJson("/api/v1/invitations/{$id}/accept")->assertOk();

        return $user->refresh();
    }

    // ---- Inviting -------------------------------------------------------------------------------------------------

    public function test_a_tenant_invites_a_family_member_to_their_tenancy(): void
    {
        Mail::fake();

        $r = $this->invite()->assertCreated()->json('data');

        $this->assertSame(['tenant', 'invited', true, 'parent', 'ten_ada', 'prop_a'], [$r['role'], $r['status'], $r['household'], $r['relation'], $r['tenantId'], $r['propertyId']]);
        $this->assertSame($this->w->tenantUser->id, $r['invitedById']);
        Mail::assertQueued(PropertyInvitationMail::class, fn ($m) => $m->hasTo('mum@family.test'));
        $this->assertTrue(AuditLog::query()->where('summary', 'like', 'Invited mum@family.test to the household of Ada Obi%')->exists());
    }

    public function test_the_invitation_gives_nothing_until_it_is_accepted(): void
    {
        $user = World::user('user', 'mum@family.test');
        $this->invite()->assertCreated();

        $this->assertSame([], $user->refresh()->tenantRecordIds());
        $this->as($user)->getJson('/api/v1/bootstrap')->assertOk();
        $this->assertSame([], collect($this->as($user)->getJson('/api/v1/bootstrap')->json('data.invoices'))->all());
    }

    public function test_an_accepted_family_member_sees_what_the_tenant_sees_but_is_not_the_tenant(): void
    {
        $mum = $this->member();

        $this->assertSame(['ten_ada'], $mum->tenantRecordIds());
        $this->assertSame('ten_ada', $mum->tenantId, 'the portal follows the tenant record');
        $this->assertTrue($mum->isHouseholdOnly());
        $this->assertFalse($this->w->tenantUser->refresh()->isHouseholdOnly());
        $invoices = collect($this->as($mum)->getJson('/api/v1/bootstrap')->json('data.invoices'))->pluck('id')->all();
        $this->assertSame([$this->w->invoice->id], $invoices);
        $this->assertSame('tenant', $mum->role);
    }

    public function test_the_tenant_and_the_manager_are_told_when_a_family_member_joins(): void
    {
        $this->member();

        $this->assertTrue(Notification::query()->where('forUserId', $this->w->tenantUser->id)->where('title', 'Invitation accepted')->exists());
        $told = Notification::query()->where('title', 'Household member joined')->get();
        $this->assertEqualsCanonicalizing([$this->w->managerA->id, $this->w->ownerA->id], $told->pluck('forUserId')->all());
        $this->assertStringContainsString("Ada Obi's unit at", $told->first()->body);
        $this->assertNull($told->first()->forRole, 'not addressed to a role, which would reach every property');
        // Another property's team is not told.
        $this->assertFalse(Notification::query()->where('title', 'Household member joined')->whereIn('forUserId', [$this->w->ownerB->id])->exists());
    }

    public function test_a_family_member_can_pay_the_tenants_invoice_but_not_save_a_card(): void
    {
        $mum = $this->member();

        $this->as($mum)->postJson('/api/v1/payments/paystack/initialize', ['invoiceId' => $this->w->invoice->id])->assertOk();
        $this->as($mum)->postJson('/api/v1/payments/paystack/initialize', ['invoiceId' => $this->w->invoice->id, 'saveCard' => true])->assertForbidden();
    }

    public function test_a_family_member_cannot_set_up_or_cancel_auto_debit_or_invite_anyone(): void
    {
        $mum = $this->member();
        $this->mandate();

        $this->as($mum)->postJson('/api/v1/auto-debit/setup')->assertForbidden();
        $this->as($mum)->deleteJson('/api/v1/auto-debit')->assertForbidden();
        $this->invite('dad@family.test', 'parent', $mum)->assertForbidden();
        $this->as($this->w->tenantUser)->getJson('/api/v1/auto-debit')->assertOk()->assertJsonPath('data.enabled', true);
    }

    // ---- Rules ------------------------------------------------------------------------------------------------------

    public function test_a_tenant_may_have_five_people_and_no_more(): void
    {
        foreach (range(1, 5) as $i) {
            $this->invite("kin{$i}@family.test", 'relative')->assertCreated();
        }

        $this->invite('kin6@family.test', 'relative')->assertStatus(422)->assertJsonFragment(['message' => 'You can have up to 5 people in your household. Remove someone first.']);
    }

    public function test_removing_someone_makes_room(): void
    {
        $ids = [];
        foreach (range(1, 5) as $i) {
            $ids[] = $this->invite("kin{$i}@family.test", 'relative')->assertCreated()->json('data.id');
        }

        $this->as($this->w->tenantUser)->deleteJson("/api/v1/household/{$ids[0]}")->assertOk();

        $this->invite('kin6@family.test', 'relative')->assertCreated();
    }

    public function test_the_same_address_cannot_be_invited_twice_and_not_the_tenants_own(): void
    {
        $this->invite()->assertCreated();

        $this->invite()->assertStatus(422)->assertJsonValidationErrors('email');
        $this->invite('ada@tenant.test', 'spouse')->assertStatus(422);
    }

    public function test_the_relation_must_be_one_of_the_known_ones(): void
    {
        $this->invite('mum@family.test', 'landlord')->assertStatus(422)->assertJsonValidationErrors('relation');
        $this->invite('not-an-email')->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_only_a_tenant_can_invite(): void
    {
        $this->invite('mum@family.test', 'parent', $this->w->managerA)->assertForbidden();
        $this->invite('mum@family.test', 'parent', $this->w->stranger)->assertForbidden();
        $this->invite('mum@family.test', 'parent', $this->w->ownerA)->assertForbidden();
    }

    public function test_a_tenant_without_a_current_tenancy_cannot_invite(): void
    {
        Lease::query()->where('id', 'lease_a')->update(['status' => 'terminated']);

        $this->invite()->assertStatus(422)->assertJsonFragment(['message' => 'You need a current tenancy to invite someone.']);
    }

    public function test_an_address_that_belongs_to_another_customer_cannot_be_invited(): void
    {
        $this->w::organization('org_other', 'Other Org');
        $far = World::user('user', 'far@family.test');
        DB::table('users')->where('id', $far->id)->update(['organizationId' => 'org_other']);

        $this->invite('far@family.test')->assertStatus(422)->assertJsonValidationErrors('email');
    }

    // ---- Seeing and ending it ---------------------------------------------------------------------------------------

    public function test_the_tenant_sees_their_household_with_who_has_joined(): void
    {
        $this->member('mum@family.test');
        $this->invite('dad@family.test', 'parent')->assertCreated();

        $rows = collect($this->as($this->w->tenantUser)->getJson('/api/v1/household')->assertOk()->json('data'))->keyBy('email');

        $this->assertSame(['active', 'invited'], [$rows['mum@family.test']['status'], $rows['dad@family.test']['status']]);
    }

    public function test_a_family_member_sees_their_own_household_listing_and_it_does_not_leak_another_tenants(): void
    {
        $this->member('mum@family.test');
        $other = World::user('tenant', 'bee@tenant.test');
        World::member($this->w->pB, $other, 'tenant', 'ten_bee');
        $this->as($other)->postJson('/api/v1/household/invitations', ['email' => 'bee.kin@family.test', 'relation' => 'sibling'])->assertCreated();

        $mine = collect($this->as($this->w->tenantUser)->getJson('/api/v1/household')->json('data'))->pluck('email')->all();
        $this->assertSame(['mum@family.test'], $mine);
    }

    public function test_removing_a_family_member_ends_their_access_and_only_the_tenant_may_do_it(): void
    {
        $mum = $this->member();
        $id = PropertyMember::query()->where('email', 'mum@family.test')->value('id');

        $this->as($mum)->deleteJson("/api/v1/household/{$id}")->assertForbidden();
        $this->as($this->w->stranger)->deleteJson("/api/v1/household/{$id}")->assertNotFound();
        $this->as($this->w->tenantUser)->deleteJson("/api/v1/household/{$id}")->assertOk();

        $this->assertSame([], $mum->refresh()->tenantRecordIds());
        $this->assertNull($mum->tenantId);
        $this->assertSame('revoked', PropertyMember::query()->find($id)->status);
        $this->assertSame([], collect($this->as($mum)->getJson('/api/v1/bootstrap')->json('data.invoices'))->all());
    }

    public function test_the_property_team_is_told_when_a_joined_member_is_removed_or_leaves_but_not_for_a_withdrawn_invite(): void
    {
        $this->member('mum@family.test');
        $this->member('dad@family.test');
        $pending = $this->invite('aunt@family.test', 'relative')->assertCreated()->json('data.id');
        $mum = PropertyMember::query()->where('email', 'mum@family.test')->value('id');
        $dad = PropertyMember::query()->where('email', 'dad@family.test')->value('id');
        $told = fn () => Notification::query()->where('title', 'Household member removed');

        $this->as($this->w->tenantUser)->deleteJson("/api/v1/household/{$pending}")->assertOk();
        $this->assertSame(0, $told()->count(), 'a withdrawn invitation gave no access');

        $this->as($this->w->tenantUser)->deleteJson("/api/v1/household/{$mum}")->assertOk();
        $this->as(User::query()->where('email', 'dad@family.test')->firstOrFail())->postJson("/api/v1/household/{$dad}/leave")->assertOk();

        $rows = $told()->get();
        $this->assertCount(4, $rows);
        $this->assertEqualsCanonicalizing([$this->w->managerA->id, $this->w->ownerA->id], $rows->pluck('forUserId')->unique()->all());
        $this->assertTrue($rows->contains(fn ($n) => str_contains($n->body, 'Mum was removed from Ada Obi')));
        $this->assertTrue($rows->contains(fn ($n) => str_contains($n->body, 'Dad left Ada Obi')));
        $this->assertFalse($told()->where('forUserId', $this->w->ownerB->id)->exists());
    }

    public function test_another_tenant_cannot_remove_my_family_member(): void
    {
        $this->member();
        $id = PropertyMember::query()->where('email', 'mum@family.test')->value('id');
        $other = World::user('tenant', 'bee@tenant.test');
        World::member($this->w->pB, $other, 'tenant', 'ten_bee');

        $this->as($other)->deleteJson("/api/v1/household/{$id}")->assertNotFound();
        $this->assertSame('active', PropertyMember::query()->find($id)->status);
    }

    public function test_a_family_member_can_leave(): void
    {
        $mum = $this->member();
        $id = PropertyMember::query()->where('email', 'mum@family.test')->value('id');

        $this->as($this->w->stranger)->postJson("/api/v1/household/{$id}/leave")->assertNotFound();
        $this->as($mum)->postJson("/api/v1/household/{$id}/leave")->assertOk();

        $this->assertSame([], $mum->refresh()->tenantRecordIds());
    }

    public function test_the_manager_can_still_see_and_remove_household_members_in_the_property_team(): void
    {
        $this->member();
        $id = PropertyMember::query()->where('email', 'mum@family.test')->value('id');

        $team = collect($this->as($this->w->managerA)->getJson('/api/v1/properties/prop_a/members')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertTrue($team['household']);
        $this->as($this->w->managerA)->deleteJson("/api/v1/properties/prop_a/members/{$id}")->assertOk();
    }

    public function test_a_family_member_who_is_also_a_tenant_elsewhere_keeps_the_tenants_powers_there(): void
    {
        $mum = $this->member();
        World::member($this->w->pB, $mum, 'tenant', 'ten_bee');                              // she is a tenant in her own right too

        $this->assertFalse($mum->refresh()->isHouseholdOnly());
        $this->assertEqualsCanonicalizing(['ten_ada', 'ten_bee'], $mum->tenantRecordIds());
        $this->invite('dad@family.test', 'parent', $mum)->assertCreated()->assertJsonPath('data.tenantId', 'ten_bee');
    }
}
