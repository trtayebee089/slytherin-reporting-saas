<?php

use App\Actions\EvaluateAlerts;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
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

Artisan::command('app:create-admin {email} {--name= : Display name}', function () {
    $email = Str::lower(trim($this->argument('email')));
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error("\"$email\" is not an email address.");

        return 1;
    }
    if (User::query()->where('email', $email)->exists()) {
        $this->error("A user with $email already exists.");

        return 1;
    }
    // No password is set or printed here: the admin chooses one through the emailed link
    User::create(['email' => $email, 'name' => (string) $this->option('name'), 'role' => Role::Admin, 'status' => UserStatus::Invited, 'password' => null]);
    Password::broker('invites')->sendResetLink(['email' => $email]);
    $this->info("Admin $email invited. The set-password link was emailed".(config('mail.default') === 'log' ? ' (MAIL_MAILER=log: see storage/logs/laravel.log).' : '.'));
})->purpose('Create an admin account that sets its own password via an emailed link');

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

// Run with `php artisan schedule:work` locally, or a cron entry calling `schedule:run` in production
Schedule::command('alerts:evaluate')->hourly()->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->daily();
