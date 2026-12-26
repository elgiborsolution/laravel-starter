<?php

namespace Tests\Feature\Examples;

use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Models\WhatsappMessage;
use ESolution\WhatsApp\Testing\WhatsAppFake;
use ESolution\WhatsApp\Testing\WhatsAppWebhook;
use Tests\TestCase;

/** Canonical app test: send through the real package (Graph API faked), then Meta's signed delivery webhook. */
class WhatsAppSendTest extends TestCase
{
    public function test_send_then_delivered_webhook_updates_the_message(): void
    {
        $wa = WhatsAppFake::fake(); // also sets the app_secret WhatsAppWebhook signs with
        $account = WhatsappAccount::factory()->default()->create(['tenant_id' => '1']);

        $this->as($this->userWith(['WhatsApp.Messages.Send']), 'POST', 'whatsapp/messages/send',
            ['whatsapp_account_id' => $account->id, 'to' => '0812345678', 'type' => 'text', 'payload' => ['body' => 'Pesanan dikirim']])->assertOk();

        $wa->assertMessageSent('0812345678', fn (array $body) => $body['text']['body'] === 'Pesanan dikirim');
        $message = WhatsappMessage::firstOrFail();
        $this->assertSame('sent', $message->status);

        WhatsAppWebhook::delivered($message)->send($this)->assertOk();
        $this->assertSame('delivered', $message->fresh()->status);
    }
}
