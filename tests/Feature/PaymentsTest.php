<?php

namespace Tests\Feature;

use ElgiborSolution\Support\Payments\PaymentReceived;
use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Testing\BniCallback;
use ESolution\BNIPayment\Testing\BniFake;
use ESolution\BriPayments\Events\BrivaPaymentPaid;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Testing\BriCallback;
use ESolution\BriPayments\Testing\BriFake;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class PaymentsTest extends TestCase
{
    /** Post a [method, uri, raw body, headers] request built by a package callback builder. */
    private function callRaw(string $method, string $uri, string $body, array $headers)
    {
        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    public function test_bni_qris_signed_callback_marks_bill_paid_once_and_replay_is_noop(): void
    {
        BniFake::fake();
        $bill = BniBilling::create(['trx_id' => 'INV-1', 'trx_amount' => '15000.00', 'qris_reference_no' => 'REF-1', 'billing_type' => 'qris']);
        Event::fake([BniBillingPaid::class]);
        $paid = BniCallback::qrisPaid($bill)->forTenant('t1');

        // tampered amount with the original signature -> rejected, nothing written
        [$method, $uri, $body, $headers] = $paid->toRequest();
        $tampered = str_replace('"15000.00"', '"1.00"', $body);
        $this->assertNotSame($body, $tampered);
        $this->callRaw($method, $uri, $tampered, $headers)->assertStatus(401);
        $this->assertNull($bill->fresh()->paid_at);

        $paid->send($this)->assertOk()->assertJson(['responseCode' => '2005200']);
        $paidAt = $bill->fresh()->paid_at;
        $this->assertNotNull($paidAt);

        $paid->send($this)->assertOk(); // redelivery
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
        Event::assertDispatched(BniBillingPaid::class, fn (PaymentReceived $p) => $p->provider() === 'bni'
            && $p->channel() === 'qris' && $p->amount() === '15000.00' && $p->tenant() === 't1' && $p->verified()
            && $p->idempotencyKey() === 'bni:qris:t1:INV-1');
        $this->assertEquals($paidAt, $bill->fresh()->paid_at);
        $this->assertSame(1, DB::table('bni_callback_logs')->count());
    }

    public function test_bri_snap_va_signed_notify_marks_bill_paid_once_and_replay_is_noop(): void
    {
        BriFake::fake();
        $bill = BriVaPaymentLog::create(['tenant_id' => null, 'bri_va_number' => '   777770000000000001', 'amount' => '50000.00', 'status' => 'WAITING_PAYMENT']);
        Event::fake([BrivaPaymentPaid::class]);
        $paid = BriCallback::brivaPaid($bill);

        [$method, $uri, $body, $headers] = $paid->toRequest();
        $this->callRaw($method, $uri, $body, ['X-SIGNATURE' => base64_encode('nope')] + $headers)->assertStatus(401);
        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);

        $paid->send($this)->assertOk()->assertJson(['responseCode' => '2003400']);
        $this->assertSame('PAID', $bill->fresh()->status);
        $paidAt = $bill->fresh()->paid_at;

        $paid->send($this)->assertOk()->assertJson(['responseCode' => '2003400']); // redelivery
        $this->assertEquals($paidAt, $bill->fresh()->paid_at);
        Event::assertDispatchedTimes(BrivaPaymentPaid::class, 1);
        Event::assertDispatched(BrivaPaymentPaid::class, fn (PaymentReceived $p) => $p->provider() === 'bri'
            && $p->channel() === 'va' && $p->amount() === '50000.00' && $p->tenant() === null && $p->verified()
            && str_starts_with($p->idempotencyKey(), 'bri:va::777770000000000001'));
        $this->assertSame(1, DB::table('bri_payment_notifications')->count());
    }

    public function test_bri_models_follow_the_configured_default_connection(): void
    {
        // Apps that switch connections at runtime (tenancy, read/write split) set database.default, not the env var.
        $default = config('database.default');
        config(['database.connections.test_alt' => config("database.connections.$default"), 'database.default' => 'test_alt']);
        try {
            $name = (new BriVaPaymentLog)->getConnectionName();
        } finally {
            config(['database.default' => $default]);
        }
        $this->assertContains($name, [null, 'test_alt'], "BRI model pinned to connection '$name'");
    }
}
