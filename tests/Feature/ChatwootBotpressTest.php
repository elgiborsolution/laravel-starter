<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatwootBotpressTest extends TestCase
{
    private function chatwootConfig(): void
    {
        config(['chatwoot.base_url' => 'https://chatwoot.test', 'chatwoot.api_token' => 'cw-server-token',
            'chatwoot.account_id' => '1', 'chatwoot.config_source' => 'env']);
        Http::fake(['chatwoot.test/*' => Http::response(['id' => 99], 200)]);
    }

    public function test_chatwoot_send_message_needs_permission_and_is_forwarded(): void
    {
        $this->chatwootConfig();
        $uri = 'chatwoot/api/v1/accounts/1/conversations/5/messages';
        $msg = ['content' => 'hello', 'message_type' => 'outgoing', 'private' => false];

        $this->postJson($uri, $msg)->assertStatus(401);
        $this->as($this->userWith(['Chatwoot.Resources.View']), 'POST', $uri, $msg)->assertForbidden();
        Http::assertNothingSent();

        $this->as($this->userWith(['Chatwoot.Messages.Send']), 'POST', $uri, $msg)->assertOk()->assertJson(['id' => 99]);
        Http::assertSent(fn ($r) => $r->method() === 'POST'
            && $r->url() === 'https://chatwoot.test/api/v1/accounts/1/conversations/5/messages'
            && $r->header('api_access_token')[0] === 'cw-server-token'
            && ! $r->hasHeader('Authorization')
            && $r['content'] === 'hello');
    }

    public function test_chatwoot_account_restriction_and_path_smuggling(): void
    {
        $this->chatwootConfig();
        $u = $this->userWith(['Chatwoot.Messages.Send', 'Chatwoot.Resources.View', 'Chatwoot.Resources.Edit']);

        $this->as($u, 'POST', 'chatwoot/api/v1/accounts/2/conversations/5/messages', ['content' => 'x'])->assertForbidden();
        $this->as($u, 'GET', 'chatwoot/platform/api/v1/users')->assertForbidden();
        foreach (['chatwoot/api/v1/accounts/1/%2e%2e/2/contacts', 'chatwoot/api/v1/accounts/1/..%2F2/contacts',
                     'chatwoot/api/v1/accounts/1/con:tacts', 'chatwoot/api/v1/accounts/1//evil.test/x'] as $p) {
            $this->assertContains($this->as($u, 'GET', $p)->status(), [400, 403, 404], $p);
        }
        Http::assertNothingSent();
    }

    public function test_chatwoot_view_permission_cannot_read_server_token_owner_profile(): void
    {
        $this->chatwootConfig();
        // Chatwoot's /api/v1/profile returns the token owner's access_token; it has no accounts segment.
        $this->as($this->userWith(['Chatwoot.Resources.View']), 'GET', 'chatwoot/api/v1/profile')->assertForbidden();
    }

    public function test_botpress_user_b_cannot_read_user_a_conversation(): void
    {
        config(['botpress.server_url' => 'http://bp.test']);
        $a = $this->userWith(['Botpress.Conversations.View', 'Botpress.Conversations.Send']);
        $b = $this->userWith(['Botpress.Conversations.View', 'Botpress.Conversations.Send']);
        Http::fake([
            'bp.test/*/conversations/laravel-'.$a->id.'/new' => Http::response(['convoId' => 42]),
            'bp.test/*' => Http::response(['ok' => true]),
        ]);

        $this->as($a, 'POST', 'botpress/api/v1/bots/bot1/mod/channel-web/conversations/x/new')->assertOk();
        $this->assertDatabaseHas('botpress_conversations', ['bot_id' => 'bot1', 'conversation_id' => '42', 'botpress_user_id' => 'laravel-'.$a->id]);

        $this->as($a, 'POST', 'botpress/api/v1/bots/bot1/mod/channel-web/conversations/x/42/get')->assertOk();
        Http::assertSent(fn ($r) => $r->url() === "http://bp.test/api/v1/bots/bot1/mod/channel-web/conversations/laravel-{$a->id}/42/get");
        $sent = count(Http::recorded());

        $this->as($b, 'POST', "botpress/api/v1/bots/bot1/mod/channel-web/conversations/laravel-{$a->id}/42/get")->assertForbidden();
        $this->as($b, 'POST', 'botpress/api/v1/bots/bot1/mod/channel-web/messages/x', ['conversationId' => 42, 'type' => 'text', 'text' => 'hi'])->assertForbidden();
        $this->assertCount($sent, Http::recorded(), 'B request reached Botpress');

        $this->as($this->userWith([]), 'POST', 'botpress/api/v1/bots/bot1/mod/channel-web/messages/x', ['conversationId' => 1])->assertForbidden();
        $this->as($a, 'GET', 'botpress/api/v1/admin/users')->assertNotFound();
        $this->assertSame(1, DB::table('botpress_conversations')->count());
    }
}
