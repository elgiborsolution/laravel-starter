<?php

namespace Tests\Feature;

use ESolution\WhatsApp\Jobs\SendMessageJob;
use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Testing\WhatsAppFake;
use ESolution\WhatsApp\Testing\WhatsAppWebhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppTest extends TestCase
{
    private WhatsAppFake $wa;

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.queue' => null, 'whatsapp.base_url' => 'https://graph.facebook.com/v23.0']);
        $this->wa = WhatsAppFake::fake(); // random app_secret / webhook_verify_token, stubs only whatsapp.base_url
    }

    private function account(string $pn = 'PN1', string $token = 'tok-a', bool $nullTenant = false): WhatsappAccount
    {
        // users from userWith() carry tenant_id '1' (users.tenant_id column)
        return WhatsappAccount::factory()->create(['name' => $pn, 'waba_id' => 'W-'.$pn, 'phone_number_id' => $pn, 'access_token' => $token,
            'is_default' => $pn === 'PN1', 'tenant_id' => $nullTenant ? null : ($pn === 'PN1' ? '1' : '2')]);
    }

    public function test_api_routes_require_auth_and_permissions(): void
    {
        $acc = $this->account();
        foreach ([['GET', 'whatsapp/templates', 'WhatsApp.Templates.View'], ['POST', 'whatsapp/messages/send', 'WhatsApp.Messages.Send'],
                     ['GET', 'whatsapp/broadcasts', 'WhatsApp.Broadcasts.View'], ['GET', "whatsapp/accounts/{$acc->id}/media/m1", 'WhatsApp.Media.View']] as [$m, $uri, $perm]) {
            $this->app['auth']->forgetGuards();
            $this->json($m, $uri)->assertStatus(401);
            $this->as($this->userWith(['WhatsApp.Templates.Sync']), $m, $uri)->assertForbidden();
            $this->assertNotContains($this->as($this->userWith([$perm]), $m, $uri, [])->status(), [401, 403], "$m $uri with $perm");
        }
    }

    public function test_webhook_verify_token_signature_and_replay_dedupe(): void
    {
        $verify = config('whatsapp.webhook_verify_token');
        $this->get('whatsapp/webhook?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=42')->assertForbidden();
        $this->get("whatsapp/webhook?hub_mode=subscribe&hub_verify_token=$verify&hub_challenge=42")->assertOk()->assertSee('42');

        $inbound = WhatsAppWebhook::inboundText('628111', 'halo', $this->account());
        (clone $inbound)->unsigned()->send($this)->assertStatus(401);
        (clone $inbound)->withSecret('wrong')->send($this)->assertStatus(401);
        $this->assertSame(0, DB::table('whatsapp_messages')->count());

        $wamid = $inbound->payload()['entry'][0]['changes'][0]['value']['messages'][0]['id'];
        $inbound->send($this)->assertOk();
        $inbound->send($this)->assertOk(); // replay (same wamid)
        $this->assertSame(1, DB::table('whatsapp_messages')->where('wa_message_id', $wamid)->count());
    }

    public function test_send_text_and_location_hit_provider_with_meta_payload(): void
    {
        $acc = $this->account();
        $u = $this->userWith(['WhatsApp.Messages.Send']);

        $this->as($u, 'POST', 'whatsapp/messages/send', ['whatsapp_account_id' => $acc->id, 'to' => '08123', 'type' => 'text', 'payload' => ['body' => 'hi', 'preview_url' => false]])->assertOk();
        $this->as($u, 'POST', 'whatsapp/messages/send', ['whatsapp_account_id' => $acc->id, 'to' => '628123', 'type' => 'location',
            'payload' => ['lat' => -6.2, 'lng' => 106.8, 'name' => 'HQ', 'address' => 'Jl X']])->assertOk();

        $this->wa->assertSentCount(2)
            ->assertMessageSent('628123', fn (array $b, $r) => $r->url() === 'https://graph.facebook.com/v23.0/PN1/messages' && $r->header('Authorization')[0] === 'Bearer tok-a'
                && $b['type'] === 'text' && $b['text'] == ['body' => 'hi', 'preview_url' => false] && $b['messaging_product'] === 'whatsapp')
            ->assertMessageSent('628123', fn (array $b) => $b['type'] === 'location' && $b['location']['latitude'] == -6.2
                && $b['location']['longitude'] == 106.8 && $b['location']['name'] === 'HQ');
        $this->assertSame(2, DB::table('whatsapp_messages')->where('status', 'sent')->where('wa_message_id', 'like', 'wamid.%')->count());
    }

    public function test_provider_failure_is_recorded_and_request_not_broken(): void
    {
        $acc = $this->account();
        $this->wa->failNext('send', 401); // Meta error body, code 190
        Queue::fake();
        $res = $this->as($this->userWith(['WhatsApp.Messages.Send']), 'POST', 'whatsapp/messages/send',
            ['whatsapp_account_id' => $acc->id, 'to' => '628123', 'type' => 'text', 'payload' => ['body' => 'hi']])->assertOk();
        $id = $res->json('message_id');
        Queue::assertPushed(SendMessageJob::class);

        try {
            app()->call([new SendMessageJob($id), 'handle']);
        } catch (\Throwable) {
            // the queue worker would retry; what matters is what is recorded on the message
        }
        $row = DB::table('whatsapp_messages')->find($id);
        $this->assertNotSame('queued', $row->status, 'provider failure not recorded on the message (still "queued")');
        $this->wa->assertSentCount(0);
    }

    public function test_user_cannot_send_through_another_tenants_account(): void
    {
        $this->account('PN1');
        $b = $this->account('PN2', 'tok-b');
        $userA = $this->userWith(['WhatsApp.Messages.Send', 'WhatsApp.Media.View'], ['tenant_id' => '1']);
        $this->assertContains($this->as($userA, 'POST', 'whatsapp/messages/send', ['whatsapp_account_id' => $b->id, 'to' => '628', 'type' => 'text', 'payload' => ['body' => 'x']])->status(), [403, 404]);
        $this->assertContains($this->as($userA, 'GET', "whatsapp/accounts/{$b->id}/media/m1")->status(), [403, 404]);
        $this->wa->assertNothingSent();
    }

    public function test_null_tenant_account_needs_accounts_manage(): void
    {
        $shared = $this->account('PN9', 'tok-shared', nullTenant: true);
        $send = ['whatsapp_account_id' => $shared->id, 'to' => '628', 'type' => 'text', 'payload' => ['body' => 'x']];

        $plain = $this->userWith(['WhatsApp.Messages.Send'], ['tenant_id' => '1']);
        $this->assertContains($this->as($plain, 'POST', 'whatsapp/messages/send', $send)->status(), [403, 404], 'null-tenant account usable without Accounts.Manage');
        $this->wa->assertNothingSent();

        $manager = $this->userWith(['WhatsApp.Messages.Send', 'WhatsApp.Accounts.Manage'], ['tenant_id' => '1']);
        $this->as($manager, 'POST', 'whatsapp/messages/send', $send)->assertOk();
        $this->wa->assertMessageSent('628', fn (array $b, $r) => $r->url() === 'https://graph.facebook.com/v23.0/PN9/messages' && $r->header('Authorization')[0] === 'Bearer tok-shared');
    }
}
