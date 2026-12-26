<?php

namespace Tests\Feature\Examples;

use ESolution\LaravelEmail\Jobs\SendEmailJob;
use ESolution\LaravelEmail\Models\BroadcastRecipient;
use ESolution\LaravelEmail\Testing\SendGridFake;
use ESolution\LaravelEmail\Testing\SendGridWebhook;
use Tests\TestCase;

/** Canonical app test: the real send job runs against SendGridFake, then SendGrid's signed event webhook. */
class EmailSendTest extends TestCase
{
    public function test_send_then_bounce_webhook_suppresses_the_address(): void
    {
        $sg = SendGridFake::fake(); // also configures the key SendGridWebhook signs with
        $recipient = BroadcastRecipient::factory()->create(['email' => 'ana@example.com', 'name' => 'Ana']);

        dispatch_sync(new SendEmailJob($recipient->broadcast_id, $recipient->id));

        $sg->assertSentCount(1)->assertSent('ana@example.com');
        $recipient->refresh();
        $this->assertSame('sent', $recipient->status);
        $this->assertNotNull($recipient->provider_message_id); // X-Message-Id from the fake

        SendGridWebhook::delivered($recipient)->add('bounce', $recipient)->send($this)->assertOk();
        $this->assertDatabaseHas('le_suppressions', ['email' => 'ana@example.com', 'reason' => 'bounce']);
        $this->assertNotNull($recipient->fresh()->bounced_at);
    }
}
