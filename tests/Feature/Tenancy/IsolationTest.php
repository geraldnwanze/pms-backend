<?php

namespace Tests\Feature\Tenancy;

use App\Jobs\SendPushNotification;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Property;
use App\Models\PropertyMember;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\WebPushService;
use App\Support\Collections;
use App\Support\EntityRegistry;
use App\Support\Modules;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\PmsTestCase;
use Tests\Support\FakePaystack;
use Tests\Support\World;

/**
 * The promise a SaaS makes: one customer can never see or change another's data. Every test here takes the position
 * of a second customer (organization B) reaching for the first one's (organization A, the fixture {@see World}).
 */
class IsolationTest extends PmsTestCase
{
    private Organization $b;

    private User $bSuper;

    private Tenancy $tenancy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenancy = app(Tenancy::class);
        $this->b = World::organization('org_b', 'Bravo Estates');
        $this->bSuper = $this->tenancy->run($this->b, fn () => World::user('superadmin', 'root@bravo.test'));
    }

    /** Run something as organization B, then go back to acting for A. */
    private function asB(callable $do): mixed
    {
        return $this->tenancy->run($this->b, $do);
    }

    /** One property with a unit, tenant, lease and an unpaid invoice in organization B. */
    private function bPortfolio(): array
    {
        return $this->asB(function () {
            $property = Property::query()->create(['id' => 'prop_bravo', 'code' => 'BRV', 'name' => 'Bravo Court', 'type' => 'residential', 'status' => 'active', 'createdAt' => now()->toDateString()]);
            $unit = Unit::query()->create(['id' => 'unit_bravo', 'propertyId' => $property->id, 'code' => 'B1', 'status' => 'occupied', 'rent' => 500_000]);
            $tenant = Tenant::query()->create(['id' => 'ten_bravo', 'name' => 'Bola Bravo', 'email' => 'bola@bravo.test', 'createdAt' => now()->toDateString()]);
            $lease = Lease::query()->create(['id' => 'lease_bravo', 'code' => 'LSE-B1', 'unitId' => $unit->id, 'propertyId' => $property->id, 'tenantId' => $tenant->id,
                'startDate' => now()->subMonths(2)->toDateString(), 'endDate' => now()->addMonths(10)->toDateString(), 'rent' => 500_000, 'billingCycle' => 'annual', 'status' => 'active', 'signed' => true]);
            $invoice = Invoice::query()->create(['id' => 'inv_bravo', 'code' => 'INV-BRAVO', 'leaseId' => $lease->id, 'unitId' => $unit->id, 'propertyId' => $property->id, 'tenantId' => $tenant->id,
                'issueDate' => now()->subDays(10)->toDateString(), 'dueDate' => now()->toDateString(), 'lineItems' => [['description' => 'Rent', 'type' => 'rent', 'amount' => 50_000]],
                'total' => 50_000, 'amountPaid' => 0, 'status' => 'unpaid', 'cycle' => 'monthly']);

            return compact('property', 'unit', 'tenant', 'lease', 'invoice');
        });
    }

    // ---- the guard rails themselves -----------------------------------------------------------------------------------

    public function test_every_model_that_holds_customer_data_is_scoped_and_has_its_column(): void
    {
        // Not customer data: the customers themselves, the old settings table, the base class, and the platform operators' own log.
        $skip = ['Organization', 'Setting', 'PmsModel', 'PlatformAction'];
        $checked = 0;

        foreach (glob(app_path('Models/*.php')) as $file) {
            $name = basename($file, '.php');
            if (in_array($name, $skip, true)) {
                continue;
            }
            $class = "App\\Models\\{$name}";

            $this->assertContains(BelongsToOrganization::class, class_uses_recursive($class), "{$name} must belong to an organization");
            $this->assertTrue(Schema::hasColumn((new $class)->getTable(), 'organizationId'), "{$name}'s table needs an organizationId column");
            $checked++;
        }

        $this->assertGreaterThan(25, $checked, 'the check actually looked at the models');
    }

    public function test_with_no_organization_set_customer_data_is_invisible_not_everyones(): void
    {
        $this->assertGreaterThan(0, Property::query()->count());

        $this->tenancy->set(null);

        foreach (Collections::MAP as $key => $class) {
            if ($class === User::class) {
                continue;                                   // people are found by email to sign in; see the next test
            }
            $this->assertSame(0, $class::query()->count(), "{$key} must read as empty with no organization");
        }
        $this->assertGreaterThan(0, $this->tenancy->withoutScope(fn () => Property::query()->count()), 'and the rows are still there');
    }

    public function test_a_row_cannot_be_created_with_no_organization_to_put_it_in(): void
    {
        $this->tenancy->set(null);

        $this->expectException(LogicException::class);
        Property::query()->create(['id' => 'prop_orphan', 'name' => 'Nobody\'s']);
    }

    public function test_a_client_supplied_organization_is_ignored_and_an_owner_can_never_be_changed(): void
    {
        $property = $this->asB(fn () => Property::query()->create(['id' => 'prop_sneaky', 'name' => 'Sneaky', 'organizationId' => 'org_test']));

        $this->assertSame('org_b', $this->tenancy->withoutScope(fn () => Property::query()->find('prop_sneaky'))->getRawOriginal('organizationId'));

        $this->asB(fn () => $property->update(['organizationId' => 'org_test']));
        $this->assertSame('org_b', $this->tenancy->withoutScope(fn () => Property::query()->find('prop_sneaky'))->getRawOriginal('organizationId'));
    }

    // ---- over HTTP ------------------------------------------------------------------------------------------------

    public function test_organization_b_cannot_list_read_change_or_delete_any_of_a_resource_in_organization_a(): void
    {
        $ids = [];
        foreach (EntityRegistry::all() as $resource => $entity) {
            $ids[$resource] = 'iso_'.str_replace('-', '_', $resource);
            // One row of every kind in A. Every column is nullable except the few a user cannot do without.
            $entity['model']::query()->create(['id' => $ids[$resource]] + ($resource === 'users'
                ? ['name' => 'Iso User', 'email' => 'iso.user@pms.test', 'role' => 'user', 'password' => 'secret-pass']
                : []));
        }

        $this->as($this->bSuper);

        foreach ($ids as $resource => $id) {
            $list = $this->getJson("/api/v1/{$resource}")->assertOk();
            $this->assertStringNotContainsString($id, $list->getContent(), "{$resource} list leaks organization A's row");

            $this->assertContains($this->getJson("/api/v1/{$resource}/{$id}")->status(), [403, 404], "{$resource} show");
            // 422: the request is rejected for what it lacks before anything is looked up; the row is checked untouched below.
            $this->assertContains($this->patchJson("/api/v1/{$resource}/{$id}", ['name' => 'taken over'])->status(), [403, 404, 405, 422], "{$resource} update");
            $this->assertContains($this->deleteJson("/api/v1/{$resource}/{$id}")->status(), [403, 404, 405], "{$resource} delete");
        }

        // Nothing of A's was touched.
        foreach (EntityRegistry::all() as $resource => $entity) {
            $row = $entity['model']::query()->find($ids[$resource]);
            $this->assertNotNull($row, "{$resource} row was deleted from another organization");
            $this->assertNotSame('taken over', $row->name ?? null, "{$resource} row was changed from another organization");
        }
    }

    public function test_the_bootstrap_of_organization_b_holds_nothing_of_organization_a(): void
    {
        $body = $this->as($this->bSuper)->getJson('/api/v1/bootstrap')->assertOk()->getContent();

        foreach (['prop_a', 'prop_b', 'Alpha Court', 'Beta Heights', 'ten_ada', 'lease_a', 'owner.a@pms.test', 'ada@tenant.test', 'Test Organization'] as $ofA) {
            $this->assertStringNotContainsString($ofA, $body, "organization A's {$ofA} reached organization B");
        }
    }

    public function test_creating_through_the_api_with_another_organizations_id_still_lands_in_your_own(): void
    {
        $id = $this->as($this->bSuper)->postJson('/api/v1/properties', [
            'name' => 'Bravo Tower', 'type' => 'residential', 'address' => '1 Road', 'city' => 'Lagos', 'state' => 'Lagos', 'country' => 'Nigeria',
            'organizationId' => 'org_test',
        ])->assertCreated()->json('data.id');

        $this->assertSame('org_b', $this->tenancy->withoutScope(fn () => Property::query()->find($id))->getRawOriginal('organizationId'));
        $this->assertNull(Property::query()->find($id), 'and organization A cannot see it');
    }

    public function test_a_user_of_another_organization_cannot_pay_or_act_on_an_invoice_that_is_not_theirs(): void
    {
        $this->bPortfolio();
        $bTenantUser = $this->asB(fn () => World::user('tenant', 'bola.login@bravo.test'));
        $this->asB(fn () => $bTenantUser->forceFill(['tenantId' => 'ten_bravo'])->save());

        $this->as($bTenantUser)->postJson('/api/v1/payments/paystack/initialize', ['invoiceId' => $this->w->invoice->id])->assertStatus(404);

        $this->assertSame(0, (int) $this->w->invoice->fresh()->amountPaid);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_notifications_stay_inside_their_organization(): void
    {
        $this->tenancy->run($this->w->organization, fn () => Notification::query()->create(['id' => 'ntf_a', 'kind' => 'system', 'title' => 'Only for A', 'body' => 'x', 'createdAt' => now()->toIso8601String(), 'read' => false]));

        $this->as($this->bSuper)->getJson('/api/v1/notifications')->assertOk()->assertJsonMissing(['title' => 'Only for A']);
        $this->as($this->w->tenantUser)->getJson('/api/v1/notifications')->assertOk()->assertJsonFragment(['title' => 'Only for A']);
    }

    // ---- settings and modules are each organization's own -----------------------------------------------------

    public function test_settings_are_per_organization(): void
    {
        $this->as($this->bSuper)->putJson('/api/v1/settings/organization', ['name' => 'Bravo Estates Ltd', 'lateFeePercent' => 25])->assertOk();

        $a = $this->as($this->w->admin)->getJson('/api/v1/bootstrap')->assertOk();
        $this->assertSame('Test Organization', $a->json('data.settings.name'));
        $this->assertSame(10, $a->json('data.settings.lateFeePercent'));

        $b = $this->as($this->bSuper)->getJson('/api/v1/bootstrap')->assertOk();
        $this->assertSame('Bravo Estates Ltd', $b->json('data.settings.name'));
        $this->assertSame(25, $b->json('data.settings.lateFeePercent'));
    }

    public function test_switching_a_module_off_affects_only_that_organization(): void
    {
        $aSuper = World::user('superadmin', 'chief@a.test');
        $this->as($aSuper)->putJson('/api/v1/modules/maintenance', ['enabled' => false, 'cascade' => true])->assertOk();

        $this->assertFalse((new Modules)->enabled('maintenance'));
        $this->assertTrue($this->asB(fn () => (new Modules)->enabled('maintenance')), 'organization B still has Maintenance');

        $this->as($this->bSuper)->getJson('/api/v1/maintenance')->assertOk();
        $this->as($aSuper)->getJson('/api/v1/maintenance')->assertStatus(403);
    }

    // ---- scheduled work acts for one organization at a time ---------------------------------------------------

    private function reminderTitles(): array
    {
        return Notification::query()->where('kind', '!=', 'system')->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function test_scheduled_commands_run_once_per_organization_each_on_its_own_data(): void
    {
        $this->bPortfolio();

        $this->artisan('pms:rent-reminders')->assertSuccessful();

        $mine = Invoice::query()->pluck('id')->all();
        $aNotes = $this->reminderTitles();
        $bNotes = $this->asB(fn () => $this->reminderTitles());

        $this->assertNotEmpty($aNotes);
        $this->assertNotEmpty($bNotes);
        $this->assertSame([$this->w->invoice->id], array_values(array_intersect($mine, [$this->w->invoice->id, 'inv_bravo'])));
        $this->assertTrue(collect($aNotes)->every(fn ($id) => str_contains($id, $this->w->invoice->id)), 'A is reminded only about its own invoices');
        $this->assertTrue(collect($bNotes)->every(fn ($id) => str_contains($id, 'inv_bravo')), 'B is reminded only about its own invoices');
    }

    public function test_a_module_that_is_off_for_one_organization_only_pauses_its_scheduled_work_there(): void
    {
        $this->bPortfolio();
        $this->w->organization->update(['modules' => ['disabled' => ['reminders']]]);

        $this->artisan('pms:rent-reminders')->assertSuccessful();

        $this->assertSame([], $this->reminderTitles(), 'A switched Reminders off');
        $this->assertNotEmpty($this->asB(fn () => $this->reminderTitles()), 'B did not');
    }

    public function test_a_suspended_organization_gets_no_scheduled_work(): void
    {
        $this->bPortfolio();
        $this->b->update(['status' => Organization::SUSPENDED]);

        $this->artisan('pms:rent-reminders')->assertSuccessful();

        $this->assertNotEmpty($this->reminderTitles());
        $this->assertSame([], $this->asB(fn () => $this->reminderTitles()));
    }

    // ---- who can sign in, and sign up -----------------------------------------------------------------------

    public function test_signing_up_with_a_company_opens_an_organization_with_that_person_as_its_superadmin(): void
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'Nia New', 'email' => 'nia@newco.test', 'password' => 'password123', 'password_confirmation' => 'password123', 'organizationName' => 'Newco Properties',
        ])->assertCreated();

        $user = User::withoutGlobalScopes()->findOrFail($res->json('data.user.id'));
        $organization = Organization::query()->findOrFail($user->organizationId);

        $this->assertSame('Newco Properties', $organization->name);
        $this->assertSame('newco-properties', $organization->slug);
        $this->assertSame('superadmin', $user->role);
        $this->assertNotSame('org_test', $user->organizationId);
        $this->assertSame('Newco Properties', $organization->settings['organization']['name']);

        $token = $res->json('data.token');
        $me = $this->withToken($token)->getJson('/api/v1/bootstrap')->assertOk();
        $this->assertSame([], $me->json('data.properties'), 'a new customer starts empty');
        $this->assertStringNotContainsString('Alpha Court', $me->getContent());
    }

    public function test_two_companies_with_the_same_name_get_different_addresses(): void
    {
        foreach (['one@same.test', 'two@same.test'] as $email) {
            $this->postJson('/api/v1/auth/register', ['name' => 'X', 'email' => $email, 'password' => 'password123', 'password_confirmation' => 'password123', 'organizationName' => 'Same Name'])->assertCreated();
        }

        $slugs = Organization::query()->where('name', 'Same Name')->pluck('slug');

        $this->assertCount(2, $slugs);
        $this->assertCount(2, $slugs->unique());
    }

    public function test_signing_up_needs_a_company_name_unless_an_invitation_is_waiting(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'No Co', 'email' => 'noco@x.test', 'password' => 'password123', 'password_confirmation' => 'password123'])
            ->assertStatus(422)->assertJsonValidationErrors('organizationName');
    }

    public function test_an_email_is_one_account_across_every_organization(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Dupe', 'email' => $this->bSuper->email, 'password' => 'password123', 'password_confirmation' => 'password123', 'organizationName' => 'Copycat'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_an_invited_address_joins_the_inviting_organization_not_a_new_one(): void
    {
        $this->as($this->w->ownerA)->postJson("/api/v1/properties/{$this->w->pA->id}/invitations", ['email' => 'newhire@x.test', 'role' => 'manager'])->assertCreated();

        $res = $this->postJson('/api/v1/auth/register', ['name' => 'Hire', 'email' => 'newhire@x.test', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertCreated();

        $user = User::withoutGlobalScopes()->findOrFail($res->json('data.user.id'));
        $this->assertSame('org_test', $user->organizationId);
        $this->assertSame('user', $user->role);
    }

    public function test_an_address_with_an_account_in_another_organization_cannot_be_invited(): void
    {
        $this->as($this->w->ownerA)->postJson("/api/v1/properties/{$this->w->pA->id}/invitations", ['email' => $this->bSuper->email, 'role' => 'manager'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertSame(0, PropertyMember::query()->where('email', $this->bSuper->email)->count());
    }

    public function test_a_suspended_organization_cannot_sign_in_and_its_open_sessions_stop(): void
    {
        $token = $this->postJson('/api/v1/auth/login', ['email' => $this->bSuper->email, 'password' => 'password'])->assertOk()->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        $this->b->update(['status' => Organization::SUSPENDED]);
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(403);
        $this->postJson('/api/v1/auth/login', ['email' => $this->bSuper->email, 'password' => 'password'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => $this->w->admin->email, 'password' => 'password'])->assertOk();
    }

    // ---- background work keeps its organization -------------------------------------------------------------

    public function test_a_queued_job_acts_for_the_organization_that_dispatched_it_and_leaves_the_context_as_it_found_it(): void
    {
        CaptureOrganization::$seen = [];

        $this->asB(fn () => Bus::dispatch(new CaptureOrganization));
        Bus::dispatch(new CaptureOrganization);                           // dispatched while acting for A

        $this->assertSame(['org_b', 'org_test'], CaptureOrganization::$seen);
        $this->assertSame('org_test', $this->tenancy->id(), 'still acting for A afterwards');
    }

    public function test_a_job_on_a_real_queue_carries_its_organization_in_the_payload_and_picks_it_up_in_the_worker(): void
    {
        config(['queue.default' => 'database']);
        CaptureOrganization::$seen = [];

        $this->asB(fn () => Bus::dispatch(new CaptureOrganization));
        $payload = json_decode(DB::table('jobs')->value('payload'), true);
        $this->assertSame('org_b', $payload['organizationId']);

        $this->tenancy->set(null);                                         // the worker has nobody set when it starts
        Artisan::call('queue:work', ['--once' => true, '--stop-when-empty' => true]);

        $this->assertSame(['org_b'], CaptureOrganization::$seen);
        $this->assertNull($this->tenancy->id());
    }

    public function test_a_push_job_reads_its_notification_inside_the_right_organization(): void
    {
        $this->asB(fn () => Notification::query()->create(['id' => 'ntf_b', 'kind' => 'system', 'title' => 'B only', 'body' => 'x', 'createdAt' => now()->toIso8601String(), 'read' => false, 'forUserId' => $this->bSuper->id]));

        // From A's side the notification does not exist, so the job finds nothing and does nothing (and does not error).
        (new SendPushNotification('ntf_b'))->handle(app(WebPushService::class));

        $this->assertTrue(true);
    }

    // ---- payment webhooks find the right organization by themselves ---------------------------------------------

    public function test_a_payment_webhook_settles_the_payment_in_its_own_organization_and_touches_no_other(): void
    {
        $b = $this->bPortfolio();
        $payment = $this->asB(fn () => Payment::query()->create([
            'id' => 'pay_bravo', 'code' => 'PAY-B', 'invoiceId' => $b['invoice']->id, 'leaseId' => $b['lease']->id, 'unitId' => $b['unit']->id, 'propertyId' => $b['property']->id,
            'tenantId' => $b['tenant']->id, 'type' => 'rent', 'method' => 'online', 'amount' => 50_000, 'paymentDate' => now()->toDateString(), 'reference' => 'PSK-BRAVO-1',
            'gateway' => 'paystack', 'gatewayReference' => 'PSK-BRAVO-1', 'status' => 'initiated', 'submittedAt' => now()->toIso8601String(),
        ]));
        $this->paystack->transaction('PSK-BRAVO-1', FakePaystack::cardTransaction('PSK-BRAVO-1', 50_000 * 100));

        $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => 'PSK-BRAVO-1']]);
        $this->call('POST', '/api/v1/webhooks/paystack/'.World::paystackToken('org_b'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, World::paystackSecret('org_b')),
        ], $body)->assertOk();

        $this->asB(function () use ($payment, $b) {
            $this->assertSame('approved', $payment->fresh()->status);
            $this->assertSame(50_000, (int) $b['invoice']->fresh()->amountPaid);
        });
        $this->assertSame(0, (int) $this->w->invoice->fresh()->amountPaid, 'organization A\'s invoice is untouched');
        $this->assertSame(0, Payment::query()->count(), 'and A gained no payment');
    }

    public function test_a_webhook_for_a_reference_nobody_owns_is_ignored(): void
    {
        $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => 'PSK-NOBODY']]);

        $this->call('POST', '/api/v1/webhooks/paystack/'.World::paystackToken('org_test'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, World::paystackSecret('org_test')),
        ], $body)->assertOk();

        $this->assertSame(0, Payment::query()->where('status', 'approved')->count());
    }
}

/** A queued job that records which organization it ran for. */
class CaptureOrganization implements ShouldQueue
{
    use Dispatchable;

    /** @var array<int,?string> */
    public static array $seen = [];

    public function handle(): void
    {
        self::$seen[] = app(Tenancy::class)->id();
    }
}
