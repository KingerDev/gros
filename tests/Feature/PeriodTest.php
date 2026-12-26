<?php

namespace Tests\Feature;

use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Hranice obdobia sú tichý zdroj chýb — posun o jeden deň nikto nevidí,
 * len čísla nesedia. Preto sú tu vypísané doslova.
 */
class PeriodTest extends TestCase
{
    /** @param  array<string, string|null>  $query */
    protected function period(array $query): Period
    {
        $request = Request::create('/analytics', 'GET', $query);
        $request->setLaravelSession(app('session.store'));

        return Period::fromRequest($request);
    }

    public function test_month_covers_the_whole_month(): void
    {
        $p = $this->period(['period' => 'month', 'ref' => '2026-02']);

        $this->assertSame('2026-02-01', $p->from->toDateString());
        $this->assertSame('2026-02-28', $p->to->toDateString());
        $this->assertSame('Február 2026', $p->label);
    }

    public function test_february_of_a_leap_year_has_29_days(): void
    {
        $p = $this->period(['period' => 'month', 'ref' => '2024-02']);

        $this->assertSame('2024-02-29', $p->to->toDateString());
    }

    public function test_previous_month_crosses_the_year_boundary(): void
    {
        $prev = $this->period(['period' => 'month', 'ref' => '2026-01'])->previous();

        $this->assertSame('2025-12-01', $prev->from->toDateString());
        $this->assertSame('2025-12-31', $prev->to->toDateString());
        $this->assertSame('December 2025', $prev->label);
    }

    /** Marec má 31 dní, február 28 — posun nesmie pretiecť do marca. */
    public function test_previous_month_of_a_31_day_month_keeps_full_months(): void
    {
        $prev = $this->period(['period' => 'month', 'ref' => '2026-03'])->previous();

        $this->assertSame('2026-02-01', $prev->from->toDateString());
        $this->assertSame('2026-02-28', $prev->to->toDateString());
    }

    public function test_year_covers_the_whole_year_and_steps_back_by_one(): void
    {
        $p = $this->period(['period' => 'year', 'ref' => '2025']);

        $this->assertSame('2025-01-01', $p->from->toDateString());
        $this->assertSame('2025-12-31', $p->to->toDateString());
        $this->assertSame('2024', $p->previous()->label);
        $this->assertSame('2024-01-01', $p->previous()->from->toDateString());
    }

    public function test_thirty_days_ends_today_and_previous_window_ends_the_day_before(): void
    {
        $today = CarbonImmutable::today();
        $p = $this->period(['period' => '30d']);

        $this->assertSame($today->subDays(30)->toDateString(), $p->from->toDateString());
        $this->assertSame($today->toDateString(), $p->to->toDateString());

        $prev = $p->previous();
        $this->assertSame($p->from->subDay()->toDateString(), $prev->to->toDateString());
        $this->assertSame(30, (int) $prev->from->diffInDays($prev->to));
    }

    public function test_all_has_no_bounds_and_no_previous(): void
    {
        $p = $this->period(['period' => 'all']);

        $this->assertNull($p->from);
        $this->assertNull($p->to);
        $this->assertNull($p->previous());
    }

    public function test_period_is_remembered_in_the_session(): void
    {
        $request = Request::create('/analytics', 'GET', ['period' => 'year', 'ref' => '2024']);
        $request->setLaravelSession($session = app('session.store'));
        Period::fromRequest($request);

        // Ďalšia stránka už parametre neposiela — obdobie sa má zachovať
        $next = Request::create('/dashboard');
        $next->setLaravelSession($session);

        $this->assertSame('2024', Period::fromRequest($next)->label);
    }

    public function test_defaults_to_the_current_month(): void
    {
        $p = $this->period([]);

        $this->assertSame('month', $p->key);
        $this->assertSame(CarbonImmutable::today()->startOfMonth()->toDateString(), $p->from->toDateString());
    }

    public function test_overview_shows_the_closed_last_month_during_the_first_week(): void
    {
        CarbonImmutable::setTestNow('2026-11-07 10:00');

        $p = $this->period(['period' => 'month'])->settled();

        $this->assertSame('2026-10-01', $p->from->toDateString());
        $this->assertSame('2026-10-31', $p->to->toDateString());
        // uzavretý mesiac sa porovná s celým predošlým
        $this->assertSame('2026-09-30', $p->comparable()->to->toDateString());
    }

    public function test_overview_switches_to_the_current_month_on_the_eighth(): void
    {
        CarbonImmutable::setTestNow('2026-11-08 10:00');

        $this->assertSame('2026-11-01', $this->period(['period' => 'month'])->settled()->from->toDateString());
    }

    public function test_a_manually_chosen_month_is_never_switched(): void
    {
        CarbonImmutable::setTestNow('2026-11-03 10:00');

        $this->assertSame('2026-11-01', $this->period(['period' => 'month', 'ref' => '2026-11'])->settled()->from->toDateString());
    }

    public function test_a_running_month_is_compared_with_the_same_days_of_last_month(): void
    {
        CarbonImmutable::setTestNow('2026-11-10 10:00');

        $prev = $this->period(['period' => 'month'])->settled()->comparable();

        $this->assertSame('2026-10-01', $prev->from->toDateString());
        $this->assertSame('2026-10-10', $prev->to->toDateString());
    }

    public function test_same_days_comparison_stops_at_the_end_of_a_shorter_month(): void
    {
        CarbonImmutable::setTestNow('2026-03-31 10:00');

        $prev = $this->period(['period' => 'month', 'ref' => '2026-03'])->comparable();

        $this->assertSame('2026-02-28', $prev->to->toDateString());
    }

    public function test_a_running_year_takes_the_same_days_of_an_earlier_year(): void
    {
        CarbonImmutable::setTestNow('2028-02-29 10:00');
        $p = $this->period(['period' => 'year', 'ref' => '2028']);

        $this->assertSame('2027-02-28', $p->sameDaysOf($p->previous())->to->toDateString());
        $this->assertSame('2028-02-29', $p->soFar()->to->toDateString());

        // uzavretý rok sa nekráti
        $closed = $this->period(['period' => 'year', 'ref' => '2027']);
        $this->assertSame('2026-12-31', $closed->sameDaysOf($closed->previous())->to->toDateString());
        $this->assertSame('2027-12-31', $closed->soFar()->to->toDateString());
    }

    /** Hľadanie z ⌘K otvorí celú históriu, no obdobie na ostatných stránkach nechá. */
    public function test_searching_all_history_does_not_change_the_remembered_period(): void
    {
        $this->period(['period' => 'month', 'ref' => '2026-02']);

        $this->assertSame('all', $this->period(['period' => 'all', 'q' => 'Lidl'])->key);
        $this->assertSame('2026-02', $this->period([])->ref);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }
}
