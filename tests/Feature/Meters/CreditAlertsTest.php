<?php

namespace Tests\Feature\Meters;

use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Meter;
use App\Models\Notification;
use App\Services\CreditAlertService;
use App\Services\NotificationService;
use App\Support\Modules;
use Illuminate\Support\Carbon;
use Tests\PmsTestCase;

/** Low-credit alerts: said once when the credit gets worse, repeated every few days while it stays that way, never to an empty unit. Today is 20 Nov 2026. */
class CreditAlertsTest extends PmsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        Invoice::query()->delete();
    }

    /** A prepaid meter used at 30 units a day (₦60 a unit): ₦1,800 a day, so "low" is under about ₦5,400. */
    private function meter(int $balance, array $over = []): Meter
    {
        return Meter::query()->create($over + [
            'id' => 'mtr_p', 'propertyId' => 'prop_a', 'unitId' => 'unit_a', 'type' => 'electricity', 'meterNumber' => 'E-100', 'unitOfMeasure' => 'kWh',
            'currentReading' => 400, 'billedReading' => 400, 'ratePerUnit' => 60, 'prepaid' => true, 'creditBalance' => $balance,
            'history' => [['date' => '2026-11-10', 'value' => 100], ['date' => '2026-11-20', 'value' => 400]],
        ]);
    }

    private function read(float $value, string $id = 'mtr_p')
    {
        return $this->as($this->w->managerA)->postJson("/api/v1/meters/{$id}/readings", ['value' => $value, 'date' => '2026-11-20']);
    }

    private function topUp(int $amount)
    {
        return $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/credit', ['amount' => $amount, 'method' => 'cash']);
    }

    private function tenantTold(string $like = '%credit%')
    {
        return Notification::query()->where('forUserId', 'ten_ada')->where('title', 'like', $like)->orderBy('createdAt')->get();
    }

    private function managersTold()
    {
        return Notification::query()->where('forRole', 'manager')->where('title', 'like', '%meter%')->get();
    }

    private function alerted(string $id = 'mtr_p'): ?string
    {
        return Meter::query()->find($id)->creditAlert;
    }

    // ---- When it gets worse ----------------------------------------------------------------------------------------------

    public function test_a_reading_that_leaves_the_credit_running_low_tells_the_tenant_and_not_the_managers(): void
    {
        $this->meter(6_000);

        $this->read(410)->assertCreated();                          // ₦600 used: ₦5,400 = 90 units, under 3 days at 31 a day

        $told = $this->tenantTold()->sole();
        $this->assertSame('Your electricity credit is running low', $told->title);
        $this->assertStringContainsString('Meter E-100 has ₦5,400 left, enough for about 2 days', $told->body);
        $this->assertSame('/portal/utilities?meter=mtr_p', $told->link);
        $this->assertCount(0, $this->managersTold(), 'running low is the tenant\'s to act on');
        $this->assertSame('low', $this->alerted());
        $this->assertSame('2026-11-20', Meter::query()->find('mtr_p')->creditAlertedOn);
    }

    public function test_credit_that_runs_out_tells_the_tenant_and_the_managers(): void
    {
        $this->meter(600);

        $this->read(410)->assertCreated();                          // exactly all of it

        $this->assertSame('Your electricity credit has run out', $this->tenantTold()->sole()->title);
        $this->assertStringContainsString('has no credit left', $this->tenantTold()->sole()->body);
        $m = $this->managersTold()->sole();
        $this->assertSame('A meter is out of credit', $m->title);
        $this->assertSame('E-100 (unit UNIT_A) has no credit left.', $m->body);
        $this->assertSame('/utilities?credit=out', $m->link);
        $this->assertSame('out', $this->alerted());
    }

    public function test_using_past_the_credit_says_how_far(): void
    {
        $this->meter(300);

        $this->read(410)->assertCreated();                          // ₦600 used, ₦300 held

        $this->assertStringContainsString('has been used ₦300 past its credit', $this->tenantTold()->sole()->body);
        $this->assertStringContainsString('overdrawn by ₦300', $this->managersTold()->sole()->body);
    }

    public function test_a_second_reading_while_it_is_still_low_says_nothing_more(): void
    {
        $this->meter(6_000);
        $this->read(410);
        $this->read(412);                                           // still low

        $this->assertCount(1, $this->tenantTold());
        $this->assertSame('low', $this->alerted());
    }

    public function test_getting_worse_from_low_to_out_is_news_but_staying_out_is_not(): void
    {
        $this->meter(6_000);
        $this->read(410);                                           // low
        $this->read(500);                                           // ₦5,400 gone and past it: out
        $this->read(520);                                           // still out, deeper

        $titles = $this->tenantTold()->pluck('title')->all();
        $this->assertSame(['Your electricity credit is running low', 'Your electricity credit has run out'], $titles);
        $this->assertCount(1, $this->managersTold());
        $this->assertSame('out', $this->alerted());
    }

    public function test_a_top_up_that_makes_it_fine_again_resets_it_so_the_next_time_is_news_again(): void
    {
        $this->meter(6_000);
        $this->read(410);
        $this->assertSame('low', $this->alerted());

        $this->topUp(50_000)->assertCreated();
        $this->assertNull($this->alerted());
        $this->assertNull(Meter::query()->find('mtr_p')->creditAlertedOn);

        Carbon::setTestNow('2026-11-21 09:00:00');                                                                                       // a day later
        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/adjust', ['amount' => -52_000, 'note' => 'Back to low for the test']);   // low again
        $this->assertCount(2, $this->tenantTold('%running low%'), 'it ran low a second time, so that is news again');
    }

    public function test_a_top_up_that_helps_but_leaves_it_low_is_quiet_and_the_next_worsening_still_speaks(): void
    {
        $this->meter(0, ['creditAlert' => 'out', 'creditAlertedOn' => '2026-11-19']);

        $this->topUp(3_000)->assertCreated();                       // out to low: better, but not fine

        $this->assertCount(0, $this->tenantTold('%running low%'), 'no news: it improved');
        $this->assertSame('low', $this->alerted());
        $this->assertSame('2026-11-19', Meter::query()->find('mtr_p')->creditAlertedOn, 'the clock for reminders is not restarted');

        $this->read(420);                                           // ₦1,200 used... still low
        $this->read(480);                                           // and now past it: out again
        $this->assertCount(1, $this->tenantTold('%has run out%'));
    }

    public function test_an_alert_is_not_sent_twice_in_one_day_even_if_asked_twice(): void
    {
        $meter = $this->meter(600);
        $this->read(410);
        Meter::query()->whereKey('mtr_p')->update(['creditAlert' => null, 'creditAlertedOn' => null]);    // forgotten, as if it recovered and fell again

        app(CreditAlertService::class)->check($meter->fresh());

        $this->assertCount(1, $this->tenantTold('%has run out%'), 'the same alert on the same day is one notification');
    }

    // ---- Who is not told -------------------------------------------------------------------------------------------------

    public function test_a_unit_nobody_holds_is_left_alone(): void
    {
        $this->meter(600);
        Lease::query()->whereKey('lease_a')->update(['status' => 'terminated']);

        $this->read(410)->assertCreated();

        $this->assertCount(0, Notification::query()->where('title', 'like', '%credit%')->get());
        $this->assertCount(0, $this->managersTold());
        $this->assertNull($this->alerted());
    }

    public function test_a_common_area_meter_tells_the_managers_when_it_runs_out_and_nobody_when_it_is_only_low(): void
    {
        $this->meter(6_000, ['id' => 'mtr_c', 'unitId' => null, 'meterNumber' => 'COMMON']);
        $this->read(410, 'mtr_c')->assertCreated();                 // low
        $this->assertCount(0, Notification::query()->where('title', 'like', '%credit%')->get());
        $this->assertCount(0, $this->managersTold());
        $this->assertSame('low', $this->alerted('mtr_c'));

        $this->read(520, 'mtr_c')->assertCreated();                 // out
        $this->assertSame('COMMON (common area) has no credit left and is overdrawn by ₦1,200.', $this->managersTold()->sole()->body);      // ₦6,000 less 110 units at ₦60
        $this->assertCount(0, $this->tenantTold(), 'there is no tenant to tell');
    }

    public function test_a_postpaid_meter_never_alerts(): void
    {
        $this->meter(0, ['prepaid' => false, 'billedReading' => 100]);

        $this->read(410)->assertCreated();

        $this->assertCount(0, Notification::query()->where('title', 'like', '%credit%')->get());
        $this->assertNull($this->alerted());
    }

    public function test_nothing_is_said_while_utilities_are_switched_off(): void
    {
        $this->meter(600);
        $this->read(410);                                           // tells, as normal
        $before = Notification::query()->count();
        Meter::query()->whereKey('mtr_p')->update(['creditAlert' => null]);
        app(Modules::class)->set('utilities', false);
        Carbon::setTestNow('2026-11-21 09:00:00');                  // a new day, so it would not just be the same notification again

        app(CreditAlertService::class)->check('mtr_p');

        $this->assertSame($before, Notification::query()->count());
        $this->assertNull($this->alerted());
    }

    public function test_the_closing_reading_at_move_out_does_not_alert_a_tenant_who_is_leaving(): void
    {
        $this->meter(600);

        $this->as($this->w->managerA)->postJson('/api/v1/leases/lease_a/terminate', ['closingReadings' => [['meterId' => 'mtr_p', 'value' => 500]]])->assertOk();

        $this->assertCount(0, $this->tenantTold('%has run out%'));
        $this->assertCount(0, $this->tenantTold('%running low%'));
        $this->assertCount(0, $this->managersTold());
    }

    public function test_an_alert_that_cannot_be_sent_never_fails_the_reading(): void
    {
        $this->meter(600);
        $this->partialMock(NotificationService::class, fn ($mock) => $mock->shouldReceive('push')->andThrow(new \RuntimeException('the broadcaster is down')));

        $this->read(410)->assertCreated();

        $this->assertSame(0, (int) Meter::query()->find('mtr_p')->creditBalance, 'the reading and its charge stand');
    }

    public function test_the_alert_service_itself_never_throws_when_a_notice_cannot_be_sent(): void
    {
        $meter = $this->meter(600);
        $this->read(410);
        Meter::query()->whereKey('mtr_p')->update(['creditAlert' => null, 'creditAlertedOn' => null]);
        $this->partialMock(NotificationService::class, fn ($mock) => $mock->shouldReceive('push')->andThrow(new \RuntimeException('the broadcaster is down')));

        app(CreditAlertService::class)->check($meter->fresh(), Carbon::parse('2026-11-21'));

        $this->assertSame('out', $this->alerted(), 'it still remembers what it tried to say');
    }

    // ---- Reminders ------------------------------------------------------------------------------------------------------

    public function test_still_out_after_three_days_the_tenant_and_managers_are_reminded(): void
    {
        $this->meter(0, ['creditAlert' => 'out', 'creditAlertedOn' => '2026-11-17']);

        $this->artisan('pms:credit-reminders')->expectsOutputToContain('Credit reminders: 1 sent, 1 meter(s) low or out.')->assertSuccessful();

        $this->assertSame('Reminder: your electricity credit has run out', $this->tenantTold()->sole()->title);
        $this->assertSame('A meter is still out of credit', $this->managersTold()->sole()->title);
        $this->assertSame('2026-11-20', Meter::query()->find('mtr_p')->creditAlertedOn);
    }

    public function test_still_low_after_three_days_only_the_tenant_is_reminded(): void
    {
        $this->meter(5_000, ['creditAlert' => 'low', 'creditAlertedOn' => '2026-11-17']);

        $this->artisan('pms:credit-reminders')->assertSuccessful();

        $this->assertSame('Reminder: your electricity credit is running low', $this->tenantTold()->sole()->title);
        $this->assertCount(0, $this->managersTold());
    }

    public function test_it_waits_the_full_three_days_and_never_reminds_twice_in_a_day(): void
    {
        $this->meter(0, ['creditAlert' => 'out', 'creditAlertedOn' => '2026-11-18']);        // two days ago

        $this->artisan('pms:credit-reminders')->expectsOutputToContain('0 sent')->assertSuccessful();
        $this->assertCount(0, $this->tenantTold());

        Meter::query()->whereKey('mtr_p')->update(['creditAlertedOn' => '2026-11-17']);
        $this->artisan('pms:credit-reminders')->expectsOutputToContain('1 sent')->assertSuccessful();
        $this->artisan('pms:credit-reminders')->expectsOutputToContain('0 sent')->assertSuccessful();
        $this->assertCount(1, $this->tenantTold());
    }

    public function test_a_meter_that_has_been_topped_up_since_is_forgotten_not_reminded(): void
    {
        $this->meter(50_000, ['creditAlert' => 'out', 'creditAlertedOn' => '2026-11-10']);   // credit changed behind the alerts' back

        $this->artisan('pms:credit-reminders')->expectsOutputToContain('0 sent')->assertSuccessful();

        $this->assertCount(0, $this->tenantTold());
        $this->assertNull($this->alerted());
    }

    public function test_a_meter_whose_tenant_has_left_is_forgotten_not_reminded(): void
    {
        $this->meter(0, ['creditAlert' => 'out', 'creditAlertedOn' => '2026-11-10']);
        Lease::query()->whereKey('lease_a')->update(['status' => 'terminated']);

        $this->artisan('pms:credit-reminders')->expectsOutputToContain('0 sent')->assertSuccessful();

        $this->assertCount(0, Notification::query()->where('title', 'like', '%credit%')->get());
        $this->assertNull($this->alerted());
    }

    public function test_the_reminder_run_does_nothing_while_utilities_are_off_and_can_be_dated(): void
    {
        $this->meter(0, ['creditAlert' => 'out', 'creditAlertedOn' => '2026-11-17']);

        $this->artisan('pms:credit-reminders', ['--date' => '2026-11-19'])->expectsOutputToContain('0 sent')->assertSuccessful();      // only two days on that date
        $this->artisan('pms:credit-reminders', ['--date' => '2026-11-20'])->expectsOutputToContain('1 sent')->assertSuccessful();

        app(Modules::class)->set('utilities', false);
        Meter::query()->whereKey('mtr_p')->update(['creditAlertedOn' => '2026-11-01']);
        $this->artisan('pms:credit-reminders')->expectsOutputToContain('switched off')->assertSuccessful();
        $this->assertCount(1, $this->tenantTold());
    }

    public function test_a_meter_that_has_just_got_worse_is_told_as_news_by_the_daily_run_not_as_a_reminder(): void
    {
        $this->meter(0, ['creditAlert' => 'low', 'creditAlertedOn' => '2026-11-10']);       // last told it was low; it is out now

        $this->artisan('pms:credit-reminders')->expectsOutputToContain('0 sent')->assertSuccessful();

        $titles = $this->tenantTold()->pluck('title')->all();
        $this->assertSame(['Your electricity credit has run out'], $titles, 'the news, not "Reminder: ..."');
        $this->assertSame('A meter is out of credit', $this->managersTold()->sole()->title);
    }
}
