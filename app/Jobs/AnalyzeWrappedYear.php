<?php

namespace App\Jobs;

use App\Models\WrappedYear;
use App\Services\WrappedAnalyst;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Ročná analýza beží po odoslaní odpovede (dispatchAfterResponse) — na serveri
 * nie je queue worker a analýza s premýšľaním trvá aj pár minút.
 */
class AnalyzeWrappedYear
{
    use Dispatchable;

    public function __construct(public int $wrappedYearId) {}

    public function handle(WrappedAnalyst $analyst): void
    {
        $row = WrappedYear::find($this->wrappedYearId);
        if (! $row) {
            return;
        }

        if (function_exists('set_time_limit')) {
            set_time_limit(900);
        }
        ignore_user_abort(true);

        $analyst->run($row);
    }
}
