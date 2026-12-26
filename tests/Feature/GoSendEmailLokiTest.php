<?php

namespace Tests\Feature;

use ESolution\GoSend\Events\GoSendStatusUpdated;
use ESolution\GoSend\Models\GoSendDelivery;
use ESolution\GoSend\Testing\GoSendFake;
use ESolution\GoSend\Testing\GoSendWebhook;
use ESolution\LaravelEmail\Jobs\SendEmailJob;
use ESolution\LaravelEmail\Models\BroadcastRecipient;
use ESolution\LaravelEmail\Models\EmailEvent;
use ESolution\LaravelEmail\Testing\SendGridFake;
use ESolution\LaravelEmail\Testing\SendGridWebhook;
use ESolution\LaravelLokiLogging\L3Logger;
use ESolution\LaravelLokiLogging\Testing\LokiFake;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GoSendEmailLokiTest extends TestCase
{
    public function test_gosend_webhook_token_required_and_update_applied_once(): void
    {
        GoSendFake::fake(); // random gosend.webhook.token
        config(['queue.default' => 'sync']);
        Event::fake([GoSendStatusUpdated::class]);
        $d = GoSendDelivery::factory()->create(['order_no' => 'GK-11-1', 'store_order_id' => 'S1']);
        $delivered = GoSendWebhook::delivered($d)->at(1648542999000);

        (clone $delivered)->withoutToken()->send($this)->assertStatus(401);
        (clone $delivered)->withToken('wrong')->send($this)->assertStatus(401);
        $this->assertNotSame('delivered', $d->fresh()->status);

        $delivered->send($this)->assertOk();
        $this->assertSame('delivered', $d->fresh()->status);
        $delivered->send($this)->assertOk(); // replay
        GoSendWebhook::confirmed($d)->at(1648542000000)->send($this)->assertOk(); // older event
        $this->assertSame('delivered', $d->fresh()->status);
        Event::assertDispatchedTimes(GoSendStatusUpdated::class, 1);
    }

    public function test_email_broadcast_permissions_header_injection_and_send(): void
    {
        config(['mail.from.address' => 'noreply@example.test', 'mail.from.name' => 'App']);
        $sg = SendGridFake::fake();
        $admin = $this->userWith(['Email.Templates.Create', 'Email.Broadcasts.Create', 'Email.Broadcasts.Edit', 'Email.Broadcasts.Send']);

        $this->as($this->userWith(['Email.Templates.View']), 'POST', 'laravel-email/broadcasts', ['name' => 'b'])->assertForbidden();

        $tpl = $this->as($admin, 'POST', 'laravel-email/templates', ['name' => 'welcome', 'subject' => 'Hi', 'html' => '<p>Hello {{name}}</p>', 'text' => 'Hello {{name}}'])
            ->assertCreated()->json('id');
        foreach ([['Bcc' => 'x@evil.test'], ['X-Campaign' => "xmas\r\nBcc: x@evil.test"], ["X-Bad\r\nName" => 'v']] as $h) {
            $this->as($admin, 'POST', 'laravel-email/broadcasts', ['name' => 'bad', 'template_id' => $tpl, 'headers' => $h])->assertStatus(422);
        }
        $bid = $this->as($admin, 'POST', 'laravel-email/broadcasts', ['name' => 'xmas', 'template_id' => $tpl, 'headers' => ['X-Campaign' => 'xmas']])
            ->assertCreated()->json('id');
        $this->as($admin, 'POST', "laravel-email/broadcasts/$bid/recipients", ['recipients' => [
            ['email' => 'a@x.test', 'name' => '<b>Ann</b>'], ['email' => 'b@x.test', 'name' => 'Ben'],
        ]])->assertOk()->assertJson(['added' => 2]);

        Queue::fake();
        $this->as($admin, 'POST', "laravel-email/broadcasts/$bid/start")->assertOk()->assertJson(['queued' => 2]);
        $this->as($admin, 'POST', "laravel-email/broadcasts/$bid/start")->assertStatus(409);
        Queue::assertPushed(SendEmailJob::class, 2);

        foreach (BroadcastRecipient::where('broadcast_id', $bid)->get() as $r) {
            app()->call([new SendEmailJob($bid, $r->id), "handle"]); // Queue is faked, run the job body directly
        }
        $html = fn (array $p) => collect($p['content'])->firstWhere('type', 'text/html')['value'];
        $sg->assertSentCount(2)->assertSent('a@x.test', fn (array $p) => $p['personalizations'][0]['headers']['X-Campaign'] === 'xmas'
            && ! str_contains($html($p), '<b>Ann</b>') && str_contains($html($p), '&lt;b&gt;Ann'));
        $this->assertSame(2, BroadcastRecipient::where('broadcast_id', $bid)->whereNotNull('sent_at')->whereNotNull('provider_message_id')->count());
    }

    public function test_email_template_subject_and_from_name_reject_crlf(): void
    {
        $admin = $this->userWith(['Email.Templates.Create']);
        $this->as($admin, 'POST', 'laravel-email/templates', ['name' => 't1', 'subject' => "Hi\r\nBcc: x@evil.test", 'html' => '<p>x</p>'])->assertStatus(422);
        $this->as($admin, 'POST', 'laravel-email/templates', ['name' => 't2', 'subject' => 'Hi', 'html' => '<p>x</p>', 'from_name' => "X\r\nBcc: x@evil.test"])->assertStatus(422);
    }

    public function test_email_sendgrid_webhook_signature_and_dedupe(): void
    {
        SendGridFake::fake(); // generated P-256 webhook key, verify on
        $bounce = SendGridWebhook::bounce('z@x.test', ['sg_event_id' => 'evt-1']);

        (clone $bounce)->unsigned()->send($this)->assertStatus(401);
        (clone $bounce)->withInvalidSignature()->send($this)->assertStatus(401);
        $this->assertSame(0, EmailEvent::count());

        $bounce->send($this)->assertOk();
        $bounce->send($this)->assertOk(); // redelivery
        $this->assertSame(1, EmailEvent::where('sg_event_id', 'evt-1')->count());
        $this->assertSame(1, DB::table('le_suppressions')->where('email', 'z@x.test')->count());
    }

    public function test_loki_push_to_faked_endpoint_and_failure_does_not_break_request(): void
    {
        config(['loki.loki.server' => 'https://loki.test/', 'loki.loki.username' => 'u', 'loki.loki.password' => 'loki-pass',
            'logging.channels.loki' => ['driver' => 'monolog', 'handler' => L3Logger::class]]);
        $loki = LokiFake::fake(); // batch_size 1: every record is pushed at once

        Log::channel('loki')->info('integration one');
        $loki->assertLogged('info', fn (string $message) => $message === 'integration one');
        Http::assertSent(fn ($r) => $r->url() === 'https://loki.test/loki/api/v1/push'
            && str_starts_with($r->header('Authorization')[0] ?? '', 'Basic '));

        // Loki down: the app request still succeeds and the line stays buffered until a later push is accepted.
        $loki->failNext(new ConnectionException('timeout'))->failNext(new ConnectionException('timeout'));
        \Route::get('test/log-then-ok', function () {
            Log::channel('loki')->error('db down');
            (new L3Logger())->flush(true);

            return response()->json(['ok' => true]);
        });
        $this->getJson('test/log-then-ok')->assertOk();
        $loki->assertNotLogged('error');
        $this->assertSame(1, Artisan::call('loki:persist'));
        $this->assertStringNotContainsString('loki-pass', Artisan::output());
        $this->assertStringContainsString('db down', (string) @file_get_contents(storage_path('logs/loki.log')));

        $this->assertSame(0, Artisan::call('loki:persist'));
        $loki->assertLogged('error', fn (string $message) => $message === 'db down');
    }
}
