<?php

namespace App\Providers;

use App\Services\Assistant\AssistantClient;
use App\Services\Assistant\ClaudeAssistantClient;
use App\Services\Assistant\ClaudeStructuredClient;
use App\Services\Assistant\StructuredClient;
use App\Services\Receipts\ClaudeReceiptExtractor;
use App\Services\Receipts\ReceiptExtractor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ReceiptExtractor::class, ClaudeReceiptExtractor::class);
        $this->app->bind(AssistantClient::class, ClaudeAssistantClient::class);
        $this->app->bind(StructuredClient::class, ClaudeStructuredClient::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // prihlásené API a web: na používateľa, aby jeden účet nezahltil server
        RateLimiter::for('gros', fn (Request $request) => Limit::perMinute(180)->by($request->user()?->id ?: $request->ip()));
    }
}
