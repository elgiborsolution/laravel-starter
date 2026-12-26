<?php

namespace Tests\Feature\Examples;

use ESolution\LaravelLokiLogging\Testing\LokiFake;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Canonical app test: assert what the app logs to Loki (the real handler runs, only the push endpoint is faked). */
class LokiLoggingTest extends TestCase
{
    public function test_app_error_is_pushed_to_loki_with_context(): void
    {
        config(['logging.default' => 'loki']); // the app routes records to the `loki` channel (LOG_CHANNEL / LOG_STACK)
        $loki = LokiFake::fake();
        Route::post('test/payments/{id}/fail', function (int $id) { // stand-in for app code
            Log::error('Payment failed', ['payment_id' => $id]);

            return response()->noContent();
        });

        $this->postJson('test/payments/123/fail')->assertNoContent();

        $loki->assertLogged('error', fn (string $message, array $context) => $message === 'Payment failed' && $context['payment_id'] === 123);
        $loki->assertNotLogged('critical');
    }
}
