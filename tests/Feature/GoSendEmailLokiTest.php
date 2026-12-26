<?php

namespace Tests\Feature;

use ESolution\GoSend\Events\GoSendStatusUpdated;
use ESolution\GoSend\Models\GoSendDelivery;
use ESolution\LaravelEmail\Contracts\MailDriver;
use ESolution\LaravelEmail\Jobs\SendEmailJob;
use ESolution\LaravelEmail\Models\BroadcastRecipient;
use ESolution\LaravelEmail\Models\EmailEvent;
use ESolution\LaravelEmail\Support\MailManager;
use ESolution\LaravelLokiLogging\L3Logger;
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
        config(['gosend.webhook.token_header' => 'Authorization', 'gosend.webhook.token' => 'gs-secret', 'queue.default' => 'sync']);
        Event::fake([GoSendStatusUpdated::class]);
        $d = GoSendDelivery::create(['order_no' => 'GK-11-1', 'store_order_id' => 'S1']);
        $body = ['type' => 'COMPLETED', 'event_date' => 1648542999000, 'booking_id' => 'GK-11-1', 'status' => 'delivered', 'booking_type' => 'instant', 'price' => 20000];

        $this->postJson('gosend/webhook', $body)->assertStatus(401);
        $this->postJson('gosend/webhook', $body, ['Authorization' => 'wrong'])->assertStatus(401);
        $this->assertNull($d->fresh()->status);

        $this->postJson('gosend/webhook', $body, ['Authorization' => 'gs-secret'])->assertOk();
        $this->assertSame('delivered', $d->fresh()->status);
        $this->postJson('gosend/webhook', $body, ['Authorization' => 'gs-secret'])->assertOk(); // replay
        $this->postJson('gosend/webhook', ['status' => 'confirmed', 'event_date' => 1648542000000] + $body, ['Authorization' => 'gs-secret'])->assertOk(); // older
        $this->assertSame('delivered', $d->fresh()->status);
        Event::assertDispatchedTimes(GoSendStatusUpdated::class, 1);
    }

    private function fakeSendGrid(): object
    {
        $mgr = new class extends MailManager {
            public array $sent = [];
            public function __construct() { parent::__construct([]); }
            public function driver(?string $name = null): MailDriver
            {
                $m = $this;
                return new class($m) implements MailDriver {
                    public function __construct(private $m) {}
                    public function send(array $msg): array { $this->m->sent[] = $msg; return ['provider_message_id' => 'sg-'.count($this->m->sent)]; }
                };
            }
        };
        $this->app->instance(MailManager::class, $mgr);

        return $mgr;
    }

    public function test_email_broadcast_permissions_header_injection_and_send(): void
    {
        config(['mail.from.address' => 'noreply@example.test', 'mail.from.name' => 'App']);
        $sg = $this->fakeSendGrid();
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
        $this->assertCount(2, $sg->sent);
        $this->assertSame(2, BroadcastRecipient::where('broadcast_id', $bid)->whereNotNull('sent_at')->whereNotNull('provider_message_id')->count());
        $html = json_encode($sg->sent);
        $this->assertStringNotContainsString('<b>Ann</b>', $html, 'recipient name not escaped in html');
    }

    public function test_email_template_subject_and_from_name_reject_crlf(): void
    {
        $admin = $this->userWith(['Email.Templates.Create']);
        $this->as($admin, 'POST', 'laravel-email/templates', ['name' => 't1', 'subject' => "Hi\r\nBcc: x@evil.test", 'html' => '<p>x</p>'])->assertStatus(422);
        $this->as($admin, 'POST', 'laravel-email/templates', ['name' => 't2', 'subject' => 'Hi', 'html' => '<p>x</p>', 'from_name' => "X\r\nBcc: x@evil.test"])->assertStatus(422);
    }

    public function test_email_sendgrid_webhook_signature_and_dedupe(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $pub = preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
        config(['esolution_email.webhook.sendgrid_public_key' => $pub, 'esolution_email.webhook.verify' => true]);

        $body = json_encode([['email' => 'z@x.test', 'event' => 'bounce', 'sg_event_id' => 'evt-1', 'timestamp' => time()]]);
        $send = function (?string $sigBody = null) use ($key, $body) {
            $ts = (string) time();
            openssl_sign($ts.($sigBody ?? $body), $sig, $key, OPENSSL_ALGO_SHA256);
            $h = ['X-Twilio-Email-Event-Webhook-Signature' => base64_encode($sig), 'X-Twilio-Email-Event-Webhook-Timestamp' => $ts, 'Content-Type' => 'application/json'];

            return $this->call('POST', 'laravel-email/webhook/sendgrid', [], [], [], $this->transformHeadersToServerVars($h), $body);
        };

        $this->call('POST', 'laravel-email/webhook/sendgrid', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(401);
        $send('tampered')->assertStatus(401);
        $this->assertSame(0, EmailEvent::count());

        $send()->assertOk();
        $send()->assertOk(); // redelivery
        $this->assertSame(1, EmailEvent::where('sg_event_id', 'evt-1')->count());
        $this->assertSame(1, DB::table('le_suppressions')->where('email', 'z@x.test')->count());
    }

    public function test_loki_push_to_faked_endpoint_and_failure_does_not_break_request(): void
    {
        config(['l3.loki.server' => 'https://loki.test/', 'l3.loki.username' => 'u', 'l3.loki.password' => 'loki-pass',
            'logging.channels.loki' => ['driver' => 'monolog', 'handler' => L3Logger::class]]);
        @unlink(storage_path('logs/loki.log'));

        Http::fake(['*' => Http::response('', 204)]);
        Log::channel('loki')->info('integration one');
        $this->assertSame(0, Artisan::call('loki:persist'));
        Http::assertSent(fn ($r) => $r->url() === 'https://loki.test/loki/api/v1/push'
            && str_starts_with($r->header('Authorization')[0] ?? '', 'Basic ')
            && str_contains($r->body(), 'integration one'));

        // Loki down: the app request still succeeds and the line stays buffered.
        Http::fake(fn () => throw new ConnectionException('timeout'));
        \Route::get('test/log-then-ok', function () {
            Log::channel('loki')->error('db down');
            (new L3Logger())->flush(true);

            return response()->json(['ok' => true]);
        });
        $this->getJson('test/log-then-ok')->assertOk();
        $this->assertSame(1, Artisan::call('loki:persist'));
        $this->assertStringNotContainsString('loki-pass', Artisan::output());
        $this->assertStringContainsString('db down', (string) @file_get_contents(storage_path('logs/loki.log')));
        @unlink(storage_path('logs/loki.log'));
        config(['l3.loki.server' => 'http://127.0.0.1:9']); // shutdown flush must not reach anything real
    }
}
