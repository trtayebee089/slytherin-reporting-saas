<?php

use App\Actions\EvaluateAlerts;
use App\Models\Client;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('alerts:evaluate {client? : Client slug; all clients when omitted}', function (EvaluateAlerts $evaluate) {
    $query = Client::query()->with('marketplaces');
    if ($slug = $this->argument('client')) {
        $query->where('slug', $slug);
    }
    foreach ($query->get() as $client) {
        $this->info("{$client->name}: ".$evaluate($client).' new alerts');
    }
})->purpose('Raise alerts from the latest data using the enabled alert rules');

// Run with `php artisan schedule:work` locally, or a cron entry calling `schedule:run` in production
Schedule::command('alerts:evaluate')->hourly()->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->daily();
