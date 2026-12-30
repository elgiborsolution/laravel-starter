<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laravel\Passport\ClientRepository;

// Package schedules (each package's AGENTS.md / README). Run `php artisan schedule:run` every minute.
// laravel-loki-logging: push buffered lines (no-op until LOG_SERVER is set).
Schedule::command('loki:persist')->everyMinute();

// laravel-approval-flow
Schedule::command('approval:process-outbox --batch=50 --recover')->everyMinute();
Schedule::command('approval:check-sla')->everyFiveMinutes();
Schedule::command('approval:metrics-snapshot')->hourly();
Schedule::command('approval:anchor-audit')->daily();
Schedule::command('approval:purge-retained')->daily();

// laravel-whatsapp-meta: enqueue due broadcasts (sends run on the queue worker) and re-dispatch broadcast
// messages still `queued` after whatsapp.broadcast.stuck_after_minutes (30; lost jobs). Keep it every minute.
Schedule::command('whatsapp:broadcast-run')->everyMinute();

// laravel-payment-bni: reconcile mirrored billings when BNI_SCHEDULE_ENABLED=true.
if (config('bni.schedule.enabled')) {
    Schedule::command('bni:reconcile')->cron(config('bni.schedule.cron'));
}

// `composer setup` / `php artisan app:setup`: idempotent first-run (and re-run) setup.
Artisan::command('app:setup', function () {
    $production = app()->isProduction();

    if (! config('app.key')) {
        if ($production) {
            $this->error('APP_KEY is not set. In production set it explicitly; generating one here would orphan encrypted data.');

            return 1;
        }
        $this->call('key:generate', ['--force' => true]); // also sets app.key for this process
    }

    $hasEnvKeys = config('passport.private_key') && config('passport.public_key');
    $hasFiles = file_exists(storage_path('oauth-private.key')) && file_exists(storage_path('oauth-public.key'));
    if (! $hasEnvKeys && ! $hasFiles) {
        if ($production) {
            $this->error('Passport keys missing: set PASSPORT_PRIVATE_KEY / PASSPORT_PUBLIC_KEY or provide storage/oauth-{private,public}.key.');

            return 1;
        }
        // --force: replaces a lone half of a pair (only one file present).
        if ($this->call('passport:keys', ['--force' => true]) !== 0) {
            $this->error('passport:keys failed.');

            return 1;
        }
    }

    if ($this->call('migrate', ['--force' => true]) !== 0) {
        return 1;
    }

    try {
        app(ClientRepository::class)->personalAccessClient('users');
    } catch (RuntimeException) {
        app(ClientRepository::class)->createPersonalAccessGrantClient(config('app.name').' Personal Access Client', 'users');
        $this->info('Created Passport personal access client.');
    }

    // laravel-accounting 5: CoA template (ACCOUNTING_COA_INDUSTRY / _ENTITY / _TIER), account roles, services, tax codes
    // (insert-missing), permissions, then accounting:doctor; non-zero when the doctor finds errors.
    if ($this->call('accounting:install', ['--no-interaction' => true]) !== 0) {
        $this->error('accounting:install failed (see the accounting:doctor table above).');

        return 1;
    }

    return $this->call('db:seed', ['--force' => true]);
})->purpose('APP_KEY (non-production only), Passport keys, migrate, personal access client, accounting:install, permissions + menu + admin seed');
