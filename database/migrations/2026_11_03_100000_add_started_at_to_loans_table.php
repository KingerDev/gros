<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kedy úver vznikol. Bez toho graf čistého imania nevie, odkedy dlh existuje,
 * a pred vznikom úveru ukazoval celú istinu ako dlh.
 *
 * Existujúcim úverom sa začiatok odhadne spätným splácaním (istina + úrok)
 * od dnešného zostatku po pôvodnú sumu; dá sa potom opraviť vo formulári.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->date('started_at')->nullable()->after('next_payment');
        });

        $month = CarbonImmutable::today()->startOfMonth();

        DB::table('loans')->where('payment', '>', 0)->whereColumn('principal', '>', 'balance')->orderBy('id')
            ->each(function ($loan) use ($month) {
                $balance = (float) $loan->balance;
                $principal = (float) $loan->principal;
                $monthlyRate = (float) $loan->rate / 100 / 12;

                $months = 0;
                while ($balance < $principal && $months < 600) {
                    $balance = ($balance + (float) $loan->payment) / (1 + $monthlyRate);
                    $months++;
                }

                DB::table('loans')->where('id', $loan->id)
                    ->update(['started_at' => $month->subMonths($months)->toDateString()]);
            });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn('started_at');
        });
    }
};
