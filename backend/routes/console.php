<?php

use App\Actions\EvaluateAlerts;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Client;
use App\Models\DataConnection;
use App\Models\User;
use App\Services\Integrations\Meta\MetaAdsSync;
use App\Services\Integrations\Meta\MetaInsightsClient;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

Artisan::command('alerts:evaluate {client? : Client slug; all clients when omitted}', function (EvaluateAlerts $evaluate) {
    $query = Client::query()->with('marketplaces');
    if ($slug = $this->argument('client')) {
        $query->where('slug', $slug);
    }
    foreach ($query->get() as $client) {
        $this->info("{$client->name}: ".$evaluate($client).' new alerts');
    }
})->purpose('Raise alerts from the latest data using the enabled alert rules');

/** Give the user a random password, activate the account and print the password once. */
$printNewPassword = function (User $user, $command): void {
    $password = Str::password(20, symbols: false);
    $user->forceFill(['password' => $password, 'status' => UserStatus::Active])->save();
    // Unused invite/reset links stop working once a password is set here
    DB::table(config('auth.passwords.users.table'))->where('email', $user->email)->delete();
    $command->newLine();
    $command->line("  Email:    {$user->email}");
    $command->line("  Password: $password");
    $command->newLine();
    $command->warn('Shown only once: save it in a password manager. Run app:set-password again to replace it.');
};

Artisan::command('app:create-admin {email} {--name= : Display name} {--show-password : Set a random password and print it here instead of emailing a set-password link}', function () use ($printNewPassword) {
    $email = Str::lower(trim($this->argument('email')));
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error("\"$email\" is not an email address.");

        return 1;
    }
    if (User::query()->where('email', $email)->exists()) {
        $this->error("A user with $email already exists.");

        return 1;
    }
    $user = User::create(['email' => $email, 'name' => (string) $this->option('name'), 'role' => Role::Admin, 'status' => UserStatus::Invited, 'password' => null]);
    if ($this->option('show-password')) {
        $printNewPassword($user, $this);
        $this->info("Admin $email created.");

        return 0;
    }
    // Default: no password is set or printed here; the admin chooses one through the emailed link
    $user->sendInvite();
    $this->info("Admin $email invited. The set-password link was emailed".(config('mail.default') === 'log' ? ' (MAIL_MAILER=log: see storage/logs/laravel.log).' : '.'));
})->purpose('Create an admin account that sets its own password via an emailed link (or --show-password)');

Artisan::command('app:set-password {email}', function () use ($printNewPassword) {
    $user = User::query()->where('email', Str::lower(trim($this->argument('email'))))->first();
    if (! $user) {
        $this->error('No user with that email.');

        return 1;
    }
    if ($user->status === UserStatus::Disabled) {
        $this->error('That account is disabled; enable it in Settings › Users first.');

        return 1;
    }
    $printNewPassword($user, $this);
    // Revoke existing sign-ins so only the new password works
    $user->tokens()->delete();
    $this->info("New password set for {$user->email}; it was signed out everywhere.");
})->purpose('Set a random password for a user (e.g. an invited admin) and print it in the terminal');

Artisan::command('app:purge-demo-data {--dry-run : Only report what would be deleted}', function () {
    if (app()->environment('production')) {
        $this->error('Refused in production.');

        return 1;
    }
    // Clients created by the old demo seeder, and the fictional people it created
    $clients = Client::query()->where('is_demo', true)->get();
    $emails = ['admin@zonalytics.test', 'ayesha@zonalytics.test', 'maria@zonalytics.test', 'tanvir@zonalytics.test', 'nusrat@zonalytics.test',
        'rafiq@zonalytics.test', 'former@zonalytics.test', 'founder@wavesrx.test', 'ops@wavesrx.test'];
    $users = User::query()->whereIn('email', $emails)->get();

    $this->table(['Demo clients', 'Demo users'], [[$clients->pluck('name')->join(', ') ?: '–', $users->pluck('email')->join(', ') ?: '–']]);
    if ($this->option('dry-run') || ($clients->isEmpty() && $users->isEmpty())) {
        $this->info($clients->isEmpty() && $users->isEmpty() ? 'Nothing to delete.' : 'Dry run: nothing deleted.');

        return 0;
    }

    DB::transaction(function () use ($clients, $users) {
        $ids = $clients->pluck('id');
        // Imported facts block deleting their import batch, so they go first; the rest cascades with the client
        foreach (['marketplace_daily_metrics', 'marketplace_period_metrics'] as $table) {
            DB::table($table)->whereIn('client_id', $ids)->delete();
        }
        Client::query()->whereKey($ids)->delete();
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $users->pluck('id'))->delete();
        User::query()->whereKey($users->pluck('id'))->delete();
    });
    foreach ($clients as $client) {
        Storage::disk('local')->deleteDirectory("imports/{$client->id}");
    }
    $this->info("Deleted {$clients->count()} demo clients (with their metrics, imports and files) and {$users->count()} demo users.");
    if (! User::query()->where('role', Role::Admin)->where('status', UserStatus::Active)->exists()) {
        $this->warn('No active admin is left: run php artisan app:create-admin you@company.com');
    }
})->purpose('Delete the demo clients, users and synthetic data the old demo seeder created');

Artisan::command('meta:connect {client : Client slug} {accounts?* : Meta ad account IDs (act_123… or 123…)} {--disconnect : Unlink every ad account}', function (MetaInsightsClient $meta) {
    $client = Client::query()->where('slug', $this->argument('client'))->first();
    if (! $client) {
        $this->error('No client with that slug.');

        return 1;
    }
    $key = ['client_id' => $client->id, 'provider' => MetaAdsSync::PROVIDER];
    if ($this->option('disconnect')) {
        DataConnection::query()->updateOrCreate($key, ['status' => 'not_connected', 'accounts' => [], 'detail' => null]);
        $this->info("Meta unlinked from {$client->name}. Days already synced stay in the reports.");

        return 0;
    }
    if (! $meta->configured()) {
        $this->error('Set META_ACCESS_TOKEN in .env first (a System User token with ads_read).');

        return 1;
    }
    if (! $this->argument('accounts')) {
        $this->error('Give at least one ad account ID.');

        return 1;
    }
    $ids = [];
    $rows = [];
    try {
        foreach ($this->argument('accounts') as $raw) {
            $a = $meta->account(MetaInsightsClient::normalizeAccountId($raw));
            $ids[] = $a['id'];
            $rows[] = [$a['id'], $a['name'], $a['currency'], $a['timezone']];
        }
    } catch (Throwable $e) {
        $this->error($e->getMessage());
        $this->line('Check that the ad account is assigned to the System User (Business settings › System users › Assign assets).');

        return 1;
    }
    $this->table(['Account', 'Name', 'Currency', 'Time zone'], $rows);
    DataConnection::query()->updateOrCreate($key, ['status' => 'connected', 'accounts' => array_values(array_unique($ids)), 'detail' => null]);
    $this->info("Linked to {$client->name}. Load history with: php artisan meta:sync {$client->slug} --since=YYYY-MM-DD");

    return 0;
})->purpose('Link a client to its Meta ad account(s) for the automatic Meta Ads sync');

Artisan::command('meta:sync {client? : Client slug; every linked client when omitted} {--since= : First day (Y-m-d); default META_LOOKBACK_DAYS ago} {--until= : Last day (Y-m-d); default yesterday}', function (MetaAdsSync $sync, MetaInsightsClient $meta) {
    if (! $meta->configured()) {
        $this->warn('META_ACCESS_TOKEN is not set: nothing to sync.');

        return 0;
    }
    foreach (['since', 'until'] as $opt) {
        $v = $this->option($opt);
        if ($v !== null && ! (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)))) {
            $this->error("--$opt must be a date like 2026-01-31.");

            return 1;
        }
    }
    if ($this->option('since') && $this->option('until') && $this->option('since') > $this->option('until')) {
        $this->error('--since is after --until.');

        return 1;
    }
    $query = Client::query()->whereIn('id', DataConnection::query()->where('provider', MetaAdsSync::PROVIDER)->select('client_id'));
    if ($slug = $this->argument('client')) {
        $query->where('slug', $slug);
    }
    $failed = 0;
    foreach ($query->orderBy('name')->get() as $client) {
        $r = $sync->sync($client, $this->option('since'), $this->option('until'));
        match ($r['status']) {
            'succeeded' => $this->info("{$client->name}: {$r['rows']} days synced ({$r['since']} → {$r['until']})"),
            'skipped' => $this->line("{$client->name}: skipped. {$r['error']}"),
            default => $this->error("{$client->name}: failed. {$r['error']}"),
        };
        $failed += $r['status'] === 'failed' ? 1 : 0;
    }

    return $failed ? 1 : 0;
})->purpose('Fetch Meta Ads daily results into the Shopify report (re-fetches recent days for late attribution)');

/*
| Sample Target Planner data for trying the parent breakdown: account targets (sales, units,
| ad spend, TACoS) and a forecast for every parent of the catalog, sized from last year's same
| period (or the previous days when last year is empty) with random growth. Forecasts are
| marked source=demo; --clear removes them again (account targets stay, edit them on the page).
*/
Artisan::command('targets:demo {client : Client slug} {month : YYYY-MM} {--marketplace=ALL : ALL or a marketplace code} {--clear : Remove the demo forecasts instead}', function (
    \App\Services\Targets\TargetPlanService $plans,
    \App\Services\Targets\TargetPerformanceService $tracker,
    \App\Services\Targets\TargetBreakdownService $breakdown,
    \App\Support\Reporting\MetricsRepository $metrics,
) {
    $client = Client::query()->where('slug', $this->argument('client'))->first();
    if (! $client) {
        $this->error('No client with that slug.');

        return 1;
    }
    if (! preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', (string) $this->argument('month'))) {
        $this->error('Month must be YYYY-MM.');

        return 1;
    }
    $mp = strtoupper((string) $this->option('marketplace'));
    [$year, $month] = \App\Support\Targets\PeriodSchedule::parseMonth($this->argument('month'));
    $plan = $plans->find($client, $mp, $year, $month);

    if ($this->option('clear')) {
        $n = $plan ? \App\Models\TargetParentValue::query()->where('target_plan_id', $plan->id)->where('source', 'demo')->delete() : 0;
        $this->info("Removed $n demo forecast values.");

        return 0;
    }

    $admin = User::query()->where('role', Role::Admin)->orderBy('id')->first();
    if (! $admin) {
        $this->error('An admin user is needed to own the plan.');

        return 1;
    }
    $scope = $tracker->scope($client, $mp);
    $periods = \App\Support\Targets\PeriodSchedule::periods($year, $month);
    $ly = fn (string $d) => \Carbon\CarbonImmutable::parse($d)->subYearNoOverflow()->toDateString();

    // Account base per period: last year's same days, else the days right before the month
    $base = [];
    foreach ($periods as $p) {
        $f = $metrics->totals($scope, new \App\Support\Reporting\DateRange($ly($p['start']), $ly($p['end'])));
        if ($f['sales'] <= 0) {
            $from = \Carbon\CarbonImmutable::parse($periods[0]['start'])->subDays($p['days'])->toDateString();
            $f = $metrics->totals($scope, new \App\Support\Reporting\DateRange($from, \Carbon\CarbonImmutable::parse($periods[0]['start'])->subDay()->toDateString()));
        }
        if ($f['sales'] <= 0) {
            $f = array_merge(\App\Support\Reporting\Facts::empty(), ['sales' => 25000, 'units' => 500, 'adSpend' => 5000, 'sessions' => 6000, 'referralFees' => 3750, 'fbaFees' => 3500, 'refunds' => 900, 'cogs' => 6000, 'promo' => 300]);
        }
        $base[$p['number']] = $f;
    }

    // Account targets: a little above the base
    $targets = [];
    foreach ($base as $n => $f) {
        $sales = round($f['sales'] * 1.15, 2);
        $ad = round($f['adSpend'] * 1.05, 2);
        $targets[] = ['period' => $n, 'metric' => 'sales', 'value' => $sales];
        $targets[] = ['period' => $n, 'metric' => 'units', 'value' => round($f['units'] * 1.1)];
        $targets[] = ['period' => $n, 'metric' => 'adSpend', 'value' => $ad];
        $targets[] = ['period' => $n, 'metric' => 'tacos', 'value' => $sales > 0 ? round($ad / $sales, 4) : 0.2];
    }
    $data = ['marketplace' => $mp, 'month' => $this->argument('month'), 'targets' => $targets, 'reason' => 'Demo targets (targets:demo)'];
    $plan = $plan ? $plans->update($plan, $admin, $data) : $plans->create($client, $admin, $data);

    // Parent forecasts: a stable random share of the account base each, with its own growth
    $parents = $breakdown->catalogParents($client, $scope->marketplaces);
    if (! $parents) {
        $this->warn('No products are listed in this marketplace scope; only account targets were set.');

        return 0;
    }
    $weights = [];
    foreach ($parents as $key) {
        mt_srand(crc32($key));
        $weights[$key] = (mt_rand(5, 100) / 100) ** 3;
    }
    $total = array_sum($weights);
    \App\Models\TargetParentValue::query()->where('target_plan_id', $plan->id)->where('source', 'demo')->delete();
    $rows = [];
    $now = now();
    foreach ($weights as $key => $w) {
        mt_srand(crc32($key.'g'));
        $g = mt_rand(95, 125) / 100;
        $gAd = mt_rand(90, 120) / 100;
        foreach ($base as $n => $f) {
            $share = $w / $total;
            $values = [
                'sales' => $f['sales'] * $share * $g,
                'units' => round($f['units'] * $share * $g),
                'promo' => $f['promo'] * $share * $g,
                'refunds' => $f['refunds'] * $share,
                'amazonFees' => ($f['referralFees'] + $f['fbaFees'] + $f['storage']) * $share * $g,
                'cogs' => $f['cogs'] * $share * $g,
                'adSpend' => $f['adSpend'] * $share * $gAd,
                'sessions' => round($f['sessions'] * $share * $g),
            ];
            foreach ($values as $metric => $value) {
                $rows[] = [
                    'target_plan_id' => $plan->id, 'parent_asin' => $key, 'period_number' => $n, 'metric' => $metric,
                    'value' => round($value, 4), 'source' => 'demo', 'updated_by' => $admin->id, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        \App\Models\TargetParentValue::query()->upsert($chunk, ['target_plan_id', 'parent_asin', 'period_number', 'metric'], ['value', 'source', 'updated_by', 'updated_at']);
    }
    $this->info(sprintf('Plan #%d (%s %s): account targets set, %d parents forecast (%d values).', $plan->id, $mp, $this->argument('month'), count($parents), count($rows)));

    return 0;
})->purpose('Fill a Target Planner month with sample targets and parent forecasts (demo data)');

// Run with `php artisan schedule:work` locally, or a cron entry calling `schedule:run` in production
Schedule::command('alerts:evaluate')->hourly()->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('meta:sync')->everyThreeHours()->withoutOverlapping();
