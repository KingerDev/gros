<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Loan;
use App\Models\User;
use App\Services\AttentionService;
use App\Services\FinanceService;
use App\Services\OutlookService;
use App\Services\RecurringPaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Splátka strhávaná z výplaty: z účtu neodíde, výplata len príde nižšia. */
class WageLoanTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $bank;

    protected Account $other;

    protected Category $salary;

    protected Loan $loan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-27 12:00');
        $this->user = User::factory()->create();
        $this->bank = $this->account('Banka', 12);
        $this->other = $this->account('Druhá banka', 800);
        $this->salary = $this->user->categories()->create(['name' => 'Mzda', 'type' => 'income', 'color' => '#2ba35a', 'position' => 1]);
        $this->loan = $this->user->loans()->create([
            'account_id' => $this->bank->id, 'kind' => 'owe', 'name' => 'Auto', 'balance' => 16_000, 'principal' => 19_200,
            'payment' => 400, 'rate' => 0, 'next_payment' => '2027-01-01', 'from_wage' => true, 'color' => '#4c8dff',
        ]);
    }

    protected function account(string $name, float $balance): Account
    {
        return $this->user->accounts()->create(['name' => $name, 'type' => 'cash', 'balance' => $balance, 'color' => '#4c8dff']);
    }

    protected function income(string $date, float $amount, ?Account $account = null): void
    {
        $this->user->transactions()->create([
            'account_id' => ($account ?? $this->bank)->id, 'category_id' => $this->salary->id, 'type' => 'income', 'amount' => $amount, 'date' => $date,
        ]);
    }

    protected function process(string $today): int
    {
        $this->travelTo($today.' 12:00');

        return app(RecurringPaymentService::class)->process();
    }

    public function test_the_payment_waits_for_the_wage_and_leaves_with_it(): void
    {
        $this->assertSame(0, $this->process('2027-01-05'));

        // drobný príjem nie je výplata
        $this->income('2027-01-06', 50);
        $this->assertSame(0, $this->process('2027-01-06'));

        $this->income('2027-01-11', 1_600, $this->other);
        $this->assertSame(1, $this->process('2027-01-12'));
        $this->assertSame(0, $this->process('2027-01-12'));

        $payment = $this->user->transactions()->where('source', 'loan')->sole();
        $this->assertSame('2027-01-11', $payment->date->toDateString());
        $this->assertSame($this->other->id, $payment->account_id);
        $this->assertSame(400.0, 800 - (float) $this->other->fresh()->balance);
        $this->assertSame(15_600.0, (float) $this->loan->fresh()->balance);
        $this->assertSame('2027-02-01', $this->loan->fresh()->next_payment->toDateString());
    }

    public function test_the_wage_can_come_before_the_payment_date(): void
    {
        $this->loan->update(['next_payment' => '2027-01-20']);
        $this->income('2027-01-09', 1_000);

        $this->assertSame(1, $this->process('2027-01-09'));
        $this->assertSame('2027-02-20', $this->loan->fresh()->next_payment->toDateString());
    }

    public function test_a_month_without_a_wage_does_not_skip_the_next_one(): void
    {
        $this->assertSame(0, $this->process('2027-01-31'));
        $this->assertSame(1, $this->process('2027-02-01'));

        $this->assertSame('2027-01-01', $this->user->transactions()->sole()->date->toDateString());
        $this->assertSame('2027-02-01', $this->loan->fresh()->next_payment->toDateString());
    }

    public function test_it_does_not_warn_about_an_empty_account(): void
    {
        $this->assertSame([], app(AttentionService::class)->forUser($this->user));

        $this->loan->update(['from_wage' => false]);
        $this->assertSame('short', app(AttentionService::class)->forUser($this->user)[0]['kind']);
    }

    public function test_the_outlook_takes_it_on_payday(): void
    {
        $this->user->transactions()->create(['account_id' => $this->bank->id, 'type' => 'expense', 'amount' => 5, 'date' => '2025-11-20']);
        foreach (range(0, 12) as $i) {
            $this->income(CarbonImmutable::parse('2025-12-11')->addMonths($i)->toDateString(), 1_000);
        }

        $outlook = app(OutlookService::class)->forUser($this->user);
        $this->assertSame(['2027-01-11', '2027-02-11'], array_slice(array_column($outlook['payments'], 'date'), 0, 2));
        $this->assertCount(6, $outlook['payments']);
        $this->assertSame(812.0, $outlook['lowest']['balance']);

        // výplata mešká a januárová splátka ešte nie je zapísaná: nesmie z výhľadu vypadnúť
        $this->travelTo('2027-01-14 12:00');
        $this->assertSame('2027-01', substr(app(OutlookService::class)->forUser($this->user)['payments'][0]['date'], 0, 7));
    }

    public function test_upcoming_payments_list_it_but_do_not_add_it_up(): void
    {
        $this->user->subscriptions()->create(['name' => 'iCloud', 'amount' => 3, 'cycle' => 'monthly', 'next_payment' => '2027-01-06', 'color' => '#9775fa']);

        $upcoming = app(FinanceService::class)->upcomingPayments($this->user);
        $this->assertSame(['iCloud', 'Auto'], array_column($upcoming['items'], 'name'));
        $this->assertSame(3.0, $upcoming['total']);
    }

    public function test_the_form_stores_it_only_for_own_debt(): void
    {
        $data = ['kind' => 'owe', 'name' => 'Auto', 'balance' => 100, 'principal' => 100, 'payment' => 10, 'rate' => 0, 'next_payment' => '2027-01-01', 'from_wage' => true];

        $this->actingAs($this->user)->post('/loans', $data)->assertSessionHasNoErrors();
        $this->assertTrue($this->user->loans()->latest('id')->first()->from_wage);

        $this->actingAs($this->user)->post('/loans', ['kind' => 'lent'] + $data)->assertSessionHasNoErrors();
        $this->assertFalse($this->user->loans()->latest('id')->first()->from_wage);
    }
}
