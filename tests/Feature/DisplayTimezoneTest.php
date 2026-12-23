<?php

namespace Goldnead\StatamicOffers\Tests\Feature;

use Goldnead\StatamicOffers\Models\Coupon;
use Goldnead\StatamicOffers\Models\Offer;
use Goldnead\StatamicOffers\Tests\TestCase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\User;

/**
 * Datum und Uhrzeit im Formular sind Anzeige-Zeit, gespeichert wird in der
 * Zeitzone der Anwendung.
 *
 * Statamic trennt die beiden: `app.timezone` ist die der Datenbank (meist UTC),
 * `statamic.system.display_timezone` die, in der Menschen Zeiten lesen und
 * tippen. Wer „18:00" als Umschaltzeit eintraegt, meint 18:00 auf seiner Uhr,
 * nicht in UTC; bei Europa/Berlin im Oktober sind das zwei Stunden Unterschied,
 * und der Flyer-Link schaltet um 20:00 statt um 18:00.
 */
class DisplayTimezoneTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('statamic.system.display_timezone', 'Europe/Berlin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function times_are_typed_and_shown_in_the_display_timezone_and_stored_in_utc(): void
    {
        $user = tap(User::make()->email('studio@example.com')->makeSuper())->save();

        $this->actingAs($user)->post(cp_route('utilities.offers.store'), [
            'name' => 'Herbst', 'handle' => 'herbst', 'product' => 'noten-paket',
            'slot' => Offer::SLOT_STANDALONE, 'active' => true, 'amount_cent' => 1000,
            'available_from' => '2026-10-01T09:00',
            'available_until' => '2026-10-31T23:59',
            'link_slug' => 'herbst', 'link_target' => '/herbst', 'link_fallback' => '/warteliste',
            'link_switch_at' => '2026-10-15T18:00',
        ])->assertSessionHasNoErrors();

        $offer = Offer::query()->where('handle', 'herbst')->firstOrFail();

        // Berlin ist im Oktober (bis zum 25.) UTC+2, danach UTC+1.
        $this->assertSame('2026-10-15 16:00:00', $offer->link_switch_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-01 07:00:00', $offer->available_from->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-31 22:59:00', $offer->available_until->utc()->format('Y-m-d H:i:s'));

        // Zurueck ins Formular in derselben Anzeige-Zeit, die getippt wurde.
        $werte = $this->actingAs($user)->get(cp_route('utilities.offers.show', ['offer' => $offer->id]))
            ->assertOk()->viewData('page')['props']['offer']['edit_values'];

        $this->assertSame('2026-10-15T18:00', $werte['link_switch_at']);
        $this->assertSame('2026-10-01T09:00', $werte['available_from']);
        $this->assertSame('2026-10-31T23:59', $werte['available_until']);
    }

    #[Test]
    public function the_switch_happens_at_the_typed_local_time(): void
    {
        $user = tap(User::make()->email('studio@example.com')->makeSuper())->save();

        $this->actingAs($user)->post(cp_route('utilities.offers.store'), [
            'name' => 'Herbst', 'handle' => 'herbst', 'product' => 'noten-paket',
            'slot' => Offer::SLOT_STANDALONE, 'active' => true, 'amount_cent' => 1000,
            'link_slug' => 'herbst', 'link_target' => '/herbst', 'link_fallback' => '/warteliste',
            'link_switch_at' => '2026-10-15T18:00',
        ])->assertSessionHasNoErrors();

        // 17:30 in Berlin: noch vor dem Umschalten.
        Carbon::setTestNow(Carbon::parse('2026-10-15 15:30:00', 'UTC'));
        $this->get('/go/herbst')->assertRedirect('/herbst');

        // 18:01 in Berlin: danach.
        Carbon::setTestNow(Carbon::parse('2026-10-15 16:01:00', 'UTC'));
        $this->get('/go/herbst')->assertRedirect('/warteliste');
    }

    /** Ein Gutschein „vom 1. bis 30. September" gilt den ersten und den letzten Tag ganz, auf der Uhr des Shops. */
    #[Test]
    public function coupon_days_are_days_in_the_display_timezone(): void
    {
        $user = tap(User::make()->email('studio@example.com')->makeSuper())->save();

        $this->actingAs($user)->post('/cp/utilities/coupons', [
            'code' => 'SEPTEMBER', 'percent' => 10, 'active' => true, 'starts_at' => '2026-09-01', 'ends_at' => '2026-09-30',
        ])->assertSessionHasNoErrors();

        $coupon = Coupon::firstWhere('code', 'SEPTEMBER');

        $this->assertSame('2026-08-31 22:00:00', $coupon->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-30 21:59:59', $coupon->ends_at->format('Y-m-d H:i:s'));

        $zeile = $this->zeile($user);
        $this->assertSame('2026-09-01', $zeile['edit_values']['starts_at']);
        $this->assertSame('2026-09-30', $zeile['edit_values']['ends_at']);
        $this->assertStringContainsString('09/01/2026', $zeile['validity']);
        $this->assertStringContainsString('09/30/2026', $zeile['validity']);
    }

    #[Test]
    public function a_generated_batch_and_the_command_use_the_same_days(): void
    {
        $user = tap(User::make()->email('studio@example.com')->makeSuper())->save();

        $this->actingAs($user)->post('/cp/utilities/coupons/generate', [
            'count' => 1, 'prefix' => 'CP-', 'percent' => 10, 'starts_at' => '2026-09-01', 'ends_at' => '2026-09-30',
        ])->assertSessionHasNoErrors();
        $this->artisan('offers:coupons:generate', [
            '--count' => 1, '--prefix' => 'CLI-', '--percent' => 10, '--from' => '2026-09-01', '--until' => '2026-09-30',
        ])->assertSuccessful();

        $this->assertSame(2, Coupon::count());

        foreach (Coupon::all() as $coupon) {
            $this->assertSame('2026-08-31 22:00:00', $coupon->starts_at->format('Y-m-d H:i:s'), $coupon->code);
            $this->assertSame('2026-09-30 21:59:59', $coupon->ends_at->format('Y-m-d H:i:s'), $coupon->code);
        }
    }

    /** Vor 1.23.2 stand der Tag als Mitternacht der App-Zeitzone in der Datenbank. Er bleibt der Tag, der getippt wurde. */
    #[Test]
    public function a_coupon_saved_before_the_change_keeps_its_days(): void
    {
        $user = tap(User::make()->email('studio@example.com')->makeSuper())->save();

        Coupon::create([
            'code' => 'ALT', 'percent' => 10, 'active' => true,
            'starts_at' => '2026-09-01 00:00:00', 'ends_at' => '2026-09-30 23:59:59',
        ]);

        $zeile = $this->zeile($user);
        $this->assertSame('2026-09-01', $zeile['edit_values']['starts_at']);
        $this->assertSame('2026-09-30', $zeile['edit_values']['ends_at']);
        $this->assertStringContainsString('09/30/2026', $zeile['validity']);

        // Nur der Name aendert sich: das Ende darf dabei nicht zwei Stunden vorruecken.
        $coupon = Coupon::firstWhere('code', 'ALT');
        $this->actingAs($user)->patch('/cp/utilities/coupons/'.$coupon->id, ['name' => 'Neuer Name'] + $zeile['edit_values'])
            ->assertSessionHasNoErrors();
        $coupon->refresh();

        $this->assertSame('Neuer Name', $coupon->name);
        $this->assertSame('2026-09-01 00:00:00', $coupon->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-30 23:59:59', $coupon->ends_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function a_coupon_may_run_for_a_single_day(): void
    {
        $user = tap(User::make()->email('studio@example.com')->makeSuper())->save();

        $this->actingAs($user)->post('/cp/utilities/coupons', [
            'code' => 'EINTAG', 'percent' => 10, 'active' => true, 'starts_at' => '2026-09-30', 'ends_at' => '2026-09-30',
        ])->assertSessionHasNoErrors();

        $this->assertSame('2026-09-30 21:59:59', Coupon::firstWhere('code', 'EINTAG')->ends_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function the_command_refuses_a_day_that_is_none(): void
    {
        foreach ([['--from' => 'quatsch'], ['--until' => '2026-02-30'], ['--from' => '2026-09-02', '--until' => '2026-09-01']] as $tage) {
            $this->artisan('offers:coupons:generate', ['--count' => 1, '--percent' => 10] + $tage)->assertExitCode(2);
        }

        $this->assertSame(0, Coupon::count());
    }

    /** @return array<string, mixed> */
    private function zeile($user): array
    {
        return $this->actingAs($user)->getJson('/cp/utilities/coupons')->assertOk()->json('data.0');
    }

    #[Test]
    public function the_screen_names_the_display_timezone(): void
    {
        $user = tap(User::make()->email('studio@example.com')->makeSuper())->save();

        $html = html_entity_decode((string) $this->actingAs($user)->get(cp_route('utilities.offers.create'))->assertOk()->getContent());

        // Die Eigenschaft der Seite, nicht irgendein Vorkommen im HTML.
        $this->assertMatchesRegularExpression('#"timezone":"Europe\\\\/Berlin"#', $html);
        $this->assertDoesNotMatchRegularExpression('#"timezone":"UTC"#', $html);
    }
}
