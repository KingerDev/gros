<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AttentionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** „Na čo sa pozrieť": len to, čo človek nevie a dá sa s tým niečo urobiť. */
class AttentionTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $account;

    protected Category $food;

    protected Category $shopping;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-26 12:00');

        $this->user = User::factory()->create();
        $this->account = $this->user->accounts()->create(['name' => 'Bežný', 'type' => 'cash', 'balance' => 320, 'color' => '#4c8dff']);
        $this->food = $this->category('Reštaurácie');
        $this->shopping = $this->category('Nákupy');
    }

    protected function category(string $name, array $attrs = []): Category
    {
        return $this->user->categories()->create(['name' => $name, 'type' => 'expense', 'color' => '#e8544e', 'position' => 1, ...$attrs]);
    }

    protected function spend(?Category $c, float $amount, string $date, ?string $note = null, array $attrs = []): Transaction
    {
        return $this->user->transactions()->create([
            'account_id' => $this->account->id, 'category_id' => $c?->id, 'type' => 'expense',
            'amount' => $amount, 'date' => $date, 'note' => $note, ...$attrs,
        ]);
    }

    protected function loan(array $attrs = []): void
    {
        $this->user->loans()->create([
            'account_id' => $this->account->id, 'kind' => 'owe', 'name' => 'Lízing', 'balance' => 8_000, 'principal' => 15_000,
            'payment' => 400, 'rate' => 0, 'next_payment' => '2027-01-05', 'color' => '#4c8dff', ...$attrs,
        ]);
    }

    /** Päť mesiacov po štyroch nákupoch — do 26. dňa vždy 80 €, zvyšok až po ňom. */
    protected function usualFood(): void
    {
        foreach (['2026-07' => 70, '2026-08' => 90, '2026-09' => 50, '2026-10' => 110, '2026-11' => 60] as $ym => $dinner) {
            foreach (['04', '11', '18', '25'] as $day) {
                $this->spend($this->food, 20, "{$ym}-{$day}", 'Obed');
            }
            $this->spend($this->food, $dinner, "{$ym}-28", 'Večera');
        }
    }

    /** @return list<array<string, mixed>> */
    protected function found(?string $kind = null): array
    {
        return array_values(array_filter(
            app(AttentionService::class)->forUser($this->user->fresh()),
            fn ($a) => $kind === null || $a['kind'] === $kind
        ));
    }

    public function test_nothing_to_say_means_an_empty_list(): void
    {
        $this->assertSame([], $this->found());

        $this->usualFood();
        foreach (['04', '11', '18', '25'] as $day) {
            $this->spend($this->food, 20, "2026-12-{$day}", 'Obed');
        }
        $this->assertSame([], $this->found());
    }

    /** Prípad, kvôli ktorému karta vznikla nanovo: prilba za 268 € medzi drobnosťami. */
    public function test_a_single_big_purchase_is_not_reported(): void
    {
        foreach (['2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $ym) {
            foreach (['03', '09', '15', '21'] as $day) {
                $this->spend($this->shopping, 9.87, "{$ym}-{$day}", 'Drobnosť '.$day);
            }
        }
        $this->spend($this->shopping, 268.45, '2026-12-14', 'Prilba Kimi Antonelli 2026');
        $this->spend($this->shopping, 189, '2026-12-15', 'Druhá prilba');
        foreach (['03', '09', '15'] as $day) {
            $this->spend($this->shopping, 9.87, "2026-12-{$day}", 'Drobnosť '.$day);
        }

        $this->assertSame([], $this->found());
    }

    public function test_an_account_that_cannot_cover_a_payment_is_reported(): void
    {
        $this->user->accounts()->create(['name' => 'Sporiaci', 'type' => 'cash', 'balance' => 9_000, 'color' => '#4c8dff']);
        $this->user->subscriptions()->create(['account_id' => $this->account->id, 'name' => 'Netflix', 'amount' => 12, 'cycle' => 'monthly', 'next_payment' => '2027-01-02', 'color' => '#e8544e']);
        $this->loan();

        $found = $this->found();

        $this->assertCount(1, $found);
        $this->assertSame('short', $found[0]['kind']);
        $this->assertSame('Lízing', $found[0]['name']);
        $this->assertSame('2027-01-05', $found[0]['date']);
        $this->assertSame([320.0, 412.0, 92.0], [$found[0]['balance'], $found[0]['due'], $found[0]['missing']]);
    }

    public function test_covered_distant_and_unassigned_payments_are_not_reported(): void
    {
        $this->loan(['payment' => 300]);
        $this->loan(['next_payment' => '2027-01-20']);
        $this->loan(['account_id' => null]);
        $this->loan(['balance' => 0]);

        $this->assertSame([], $this->found());
    }

    public function test_money_coming_back_before_the_payment_counts(): void
    {
        $this->loan(['name' => 'Kamarát', 'kind' => 'lent', 'payment' => 100, 'next_payment' => '2027-01-05']);
        $this->loan();

        $this->assertSame([], $this->found());
    }

    public function test_a_category_running_ahead_of_its_usual_pace_is_reported(): void
    {
        $this->usualFood();
        foreach (['03' => 30, '08' => 35, '14' => 32, '20' => 25, '24' => 28] as $day => $amount) {
            $this->spend($this->food, $amount, sprintf('2026-12-%02d', $day), $amount > 30 ? 'Wolt' : 'Obed');
        }
        // zapísané dopredu — ešte sa neminulo
        $this->spend($this->food, 60, '2026-12-30', 'Silvester');

        $found = $this->found();

        $this->assertCount(1, $found);
        $this->assertSame('pace', $found[0]['kind']);
        $this->assertSame($this->food->id, $found[0]['category_id']);
        // zvyčajne do 26. dňa 80 €, nie suma za celý mesiac
        $this->assertSame([150.0, 80.0, 0.0, 26], [$found[0]['spent'], $found[0]['usual'], $found[0]['skipped'], $found[0]['day']]);
        $this->assertSame([['name' => 'Obed', 'amount' => 83.0], ['name' => 'Wolt', 'amount' => 67.0]], $found[0]['top']);
    }

    public function test_pace_leaves_big_purchases_and_events_out_of_the_sum(): void
    {
        $this->usualFood();
        foreach (['03', '08', '14', '20'] as $day) {
            $this->spend($this->food, 30, "2026-12-{$day}", 'Obed');
        }
        $this->spend($this->food, 200, '2026-12-12', 'Oslava');
        $event = $this->user->events()->create(['name' => 'Dublin', 'starts_on' => '2026-12-05', 'ends_on' => '2026-12-09', 'color' => '#22b8cf']);
        $this->spend($this->food, 45, '2026-12-06', 'Pub', ['event_id' => $event->id]);

        $found = $this->found('pace');

        $this->assertSame([120.0, 200.0], [$found[0]['spent'], $found[0]['skipped']]);
    }

    public function test_pace_waits_for_the_second_week_and_enough_history(): void
    {
        $this->usualFood();
        foreach (['01', '02', '03', '04'] as $day) {
            $this->spend($this->food, 60, "2026-12-{$day}");
        }
        $this->travelTo('2026-12-07 12:00');
        $this->assertSame([], $this->found('pace'));

        $this->travelTo('2026-12-08 12:00');
        $this->user->transactions()->where('date', '<', '2026-09-01')->delete();
        $this->assertSame([], $this->found('pace'));
    }

    public function test_a_steady_payment_that_got_more_expensive_is_reported(): void
    {
        $phone = $this->category('Telefón');
        foreach (['2026-08', '2026-09', '2026-10', '2026-11'] as $ym) {
            $this->spend($phone, 19, "{$ym}-14", 'Orange faktúra');
        }
        $this->spend($phone, 24, '2026-12-14', 'orange faktúra');

        $found = $this->found();

        $this->assertCount(1, $found);
        $this->assertSame('price', $found[0]['kind']);
        $this->assertSame([19.0, 24.0], [$found[0]['before'], $found[0]['amount']]);
    }

    public function test_a_bill_that_always_varies_did_not_get_more_expensive(): void
    {
        $energy = $this->category('Energie');
        foreach (['2026-08' => 41, '2026-09' => 55, '2026-10' => 48, '2026-11' => 60, '2026-12' => 78] as $ym => $amount) {
            $this->spend($energy, $amount, "{$ym}-10", 'Elektrina');
        }

        $this->assertSame([], $this->found());
    }

    public function test_a_monthly_payment_outside_subscriptions_is_offered(): void
    {
        $sport = $this->category('Šport');
        foreach (['2026-09', '2026-10', '2026-11', '2026-12'] as $ym) {
            $this->spend($sport, 35, "{$ym}-05", 'Posilňovňa');
            // obchod, kam sa chodí častejšie, pravidelná platba nie je
            $this->spend($this->shopping, 35, "{$ym}-06", 'Lidl');
            $this->spend($this->shopping, 35, "{$ym}-16", 'Lidl');
        }

        $found = $this->found();

        $this->assertCount(1, $found);
        $this->assertSame('regular', $found[0]['kind']);
        $this->assertSame(['Posilňovňa', 35.0, 4, '2027-01-05'], [$found[0]['name'], $found[0]['amount'], $found[0]['count'], $found[0]['next']]);
        $this->assertSame([$sport->id, $this->account->id], [$found[0]['category_id'], $found[0]['account_id']]);
    }

    public function test_known_cancelled_and_loan_payments_are_not_offered(): void
    {
        $this->user->subscriptions()->create(['name' => 'Netflix Premium', 'amount' => 17.99, 'cycle' => 'monthly', 'next_payment' => '2027-01-12', 'color' => '#e8544e']);
        $car = $this->category('Auto');
        $this->loan(['name' => 'Úver na auto', 'account_id' => null, 'category_id' => $car->id]);

        foreach (['2026-09', '2026-10', '2026-11', '2026-12'] as $ym) {
            $this->spend($this->shopping, 13.99, "{$ym}-12", 'NETFLIX');
            $this->spend($car, 400, "{$ym}-15", 'VÚB splátka');
            $this->spend($this->shopping, 5, "{$ym}-15", 'iCloud', ['source' => 'subscription']);
        }
        foreach (['2026-07', '2026-08', '2026-09', '2026-10'] as $ym) {
            $this->spend($this->shopping, 25, "{$ym}-03", 'Zrušený kurz');
        }

        $this->assertSame([], $this->found());
    }

    public function test_the_dashboard_sends_it_whatever_period_is_chosen(): void
    {
        $this->loan();

        $this->actingAs($this->user)->get('/dashboard?period=month&ref=2026-03')->assertInertia(fn (Assert $page) => $page
            ->has('attention', 1)
            ->where('attention.0.kind', 'short')
            ->missing('anomalies')
            ->missing('insights')
        );
    }
}
