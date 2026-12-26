<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laravel\Passport\ClientRepository;

// laravel-loki-logging: push buffered lines (no-op until LOG_SERVER is set).
Schedule::command('loki:persist')->everyMinute();

// laravel-payment-bni: reconcile mirrored billings when BNI_SCHEDULE_ENABLED=true.
if (config('bni.schedule.enabled')) {
    Schedule::command('bni:reconcile')->cron(config('bni.schedule.cron'));
}

// `composer setup` / `php artisan app:setup`: idempotent first-run (and re-run) setup.
Artisan::command('app:setup', function () {
    if (! config('app.key')) {
        $this->call('key:generate', ['--force' => true]); // also sets app.key for this process
    }
    $this->call('migrate', ['--force' => true]);

    if (! config('passport.private_key') && ! file_exists(storage_path('oauth-private.key'))) {
        $this->call('passport:keys');
    }
    try {
        app(ClientRepository::class)->personalAccessClient('users');
    } catch (RuntimeException) {
        app(ClientRepository::class)->createPersonalAccessGrantClient(config('app.name').' Personal Access Client', 'users');
        $this->info('Created Passport personal access client.');
    }

    $this->call('db:seed', ['--force' => true]);
})->purpose('Generate APP_KEY if missing, migrate, Passport keys + personal client, sync permissions, seed admin');
