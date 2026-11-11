<?php

namespace App\Providers;

use App\Services\Ask\AskModel;
use App\Services\Ask\OpenAiAskModel;
use App\Services\Reporting\InventoryService;
use App\Support\Reporting\DataFreshness;
use App\Support\Reporting\MetricsRepository;
use App\Support\Tenancy\ClientAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per-request caches (data freshness, inventory snapshot) live in these singletons
        $this->app->scoped(MetricsRepository::class);
        $this->app->scoped(DataFreshness::class);
        $this->app->scoped(InventoryService::class);
        $this->app->scoped(ClientAccess::class);
        // Ask the Data wording: OpenAI when OPENAI_API_KEY is set, otherwise the rule engine's own text
        $this->app->bind(AskModel::class, OpenAiAskModel::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        Password::defaults(function () {
            $rule = Password::min(10)->letters()->numbers();

            return $this->app->isProduction() ? $rule->mixedCase()->uncompromised() : $rule;
        });

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('ask', fn (Request $request) => Limit::perMinute(20)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('imports', fn (Request $request) => Limit::perMinute(30)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('login-ip', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
    }
}
