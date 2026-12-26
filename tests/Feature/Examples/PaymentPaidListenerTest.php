<?php

namespace Tests\Feature\Examples;

use ESolution\BNIPayment\Clients\BniVaClient;
use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Testing\BniCallback;
use ESolution\BNIPayment\Testing\BniFake;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Listeners\MarkOrderPaid;
use Tests\TestCase;

/**
 * Canonical app test for a bank integration: the app creates the bill through the faked bank, the bank's signed
 * callback hits the real package route, the package fires its paid event and the app's queued listener runs.
 * BRI is the same shape (BriFake + BriCallback::brivaPaid / qrisPaid); BCA is outbound only (BcaFake).
 */
class PaymentPaidListenerTest extends TestCase
{
    public function test_va_paid_callback_runs_the_app_listener_once(): void
    {
        $bni = BniFake::fake();
        Event::listen(BniBillingPaid::class, MarkOrderPaid::class); // the app registers this in a service provider
        DB::table('test_orders')->insert(['invoice_no' => 'INV-1', 'amount' => '150000.00']);

        // App code under test would do this when the order is placed.
        app(BniVaClient::class)->createVa(
            ['type' => 'createbilling', 'client_id' => config('bni.client_id'), 'trx_id' => 'INV-1', 'trx_amount' => '150000', 'billing_type' => 'c', 'customer_name' => 'Budi'],
            config('bni.client_id'), '', config('bni.secret'),
        );
        $bni->assertVaCreated(fn (array $p) => $p['trx_id'] === 'INV-1' && $p['trx_amount'] === '150000');

        $paid = BniCallback::vaPaid(BniBilling::where('trx_id', 'INV-1')->firstOrFail());
        $paid->send($this)->assertOk()->assertJson(['status' => '000']);
        $paid->send($this)->assertOk()->assertJson(['status' => '000']); // bank redelivery: no second event

        $order = DB::table('test_orders')->where('invoice_no', 'INV-1')->first();
        $this->assertNotNull($order->paid_at);
        $this->assertSame(0, bccomp((string) $order->paid_amount, '150000.00', 2));
        $this->assertSame(1, MarkOrderPaid::$runs);
    }

    protected function tearDown(): void
    {
        MarkOrderPaid::$runs = 0;
        parent::tearDown();
    }
}
