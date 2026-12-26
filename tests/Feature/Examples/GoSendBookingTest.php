<?php

namespace Tests\Feature\Examples;

use ESolution\GoSend\Facades\GoSend;
use ESolution\GoSend\Testing\GoSendFake;
use ESolution\GoSend\Testing\GoSendWebhook;
use Tests\TestCase;

/** Canonical app test: book through the real client (GoSend hosts faked), then GoSend's token-authenticated webhook. */
class GoSendBookingTest extends TestCase
{
    public function test_booking_then_delivered_webhook_updates_the_delivery(): void
    {
        $gosend = GoSendFake::fake(); // also sets the webhook token GoSendWebhook sends

        $delivery = GoSend::createBooking(['paymentType' => 3, 'shipment_method' => 'Instant', 'routes' => [[
            'originLatLong' => '-6.1,106.8', 'destinationLatLong' => '-6.2,106.9', 'item' => 'Box', 'storeOrderId' => 'INV-1',
        ]]]);
        $gosend->assertBookingCreated(fn (array $p) => $p['routes'][0]['storeOrderId'] === 'INV-1');
        $this->assertSame('INV-1', $delivery->store_order_id);

        // The webhook queues ProcessWebhook: phpunit.xml uses the sync queue, so the update is visible at once.
        GoSendWebhook::delivered($delivery)->send($this)->assertOk();
        $this->assertSame('delivered', $delivery->fresh()->status);
    }
}
