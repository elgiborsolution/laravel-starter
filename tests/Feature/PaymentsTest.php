<?php

namespace Tests\Feature;

use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Services\BniQrisAuth;
use ESolution\BriPayments\Events\BrivaPaymentNotified;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Support\SnapSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class PaymentsTest extends TestCase
{
    private string $bniPubPath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bniPubPath = storage_path('framework/testing/bni-pub-'.getmypid().'.pem');
    }

    protected function tearDown(): void
    {
        @unlink($this->bniPubPath);
        parent::tearDown();
    }

    private function rsa(): array
    {
        $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        return [$k, openssl_pkey_get_details($k)['key']];
    }

    private function asymSig($priv, string $clientKey, string $ts): string
    {
        openssl_sign("$clientKey|$ts", $sig, $priv, OPENSSL_ALGO_SHA256);

        return base64_encode($sig);
    }

    public function test_bni_qris_signed_callback_marks_bill_paid_once_and_replay_is_noop(): void
    {
        [$priv, $pub] = $this->rsa();
        $pubPath = $this->bniPubPath;
        @mkdir(dirname($pubPath), 0777, true);
        file_put_contents($pubPath, $pub);
        $client = ['client_secret' => 'bni-s3cret', 'public_key_path' => $pubPath, 'signature_type' => 1];
        config(['bni.callback' => ['QRIS-CLIENT' => $client]]);

        BniBilling::create(['trx_id' => 'INV-1', 'trx_amount' => '15000.00', 'qris_reference_no' => 'REF-1', 'billing_type' => 'qris']);
        Event::fake([BniBillingPaid::class]);

        $ts = now()->format('Y-m-d\TH:i:sP');
        $token = $this->postJson('api/bni/t1/snap/v1.0/access-token/b2b', ['grantType' => 'client_credentials'], [
            'X-CLIENT-KEY' => 'QRIS-CLIENT', 'X-TIMESTAMP' => $ts, 'X-SIGNATURE' => $this->asymSig($priv, 'QRIS-CLIENT', $ts),
        ])->assertOk()->json('accessToken');
        $this->assertNotEmpty($token);

        $path = '/api/bni/t1/snap/v1.0/qr/qr-mpm-notify';
        $body = ['originalReferenceNo' => 'REF-1', 'originalPartnerReferenceNo' => 'INV-1', 'latestTransactionStatus' => '00',
            'transactionStatusDesc' => 'Success', 'amount' => ['value' => '15000.00', 'currency' => 'IDR'],
            'additionalInfo' => ['paidTime' => now()->toIso8601String()]];
        $sign = fn ($b) => (new BniQrisAuth($client))->buildRequestSignature('POST', $path, json_encode($b), $ts, $token);
        $h = ['Authorization' => "Bearer $token", 'X-TIMESTAMP' => $ts, 'X-PARTNER-ID' => 'p', 'X-EXTERNAL-ID' => '1', 'CHANNEL-ID' => '95221'];

        // tampered amount with the original signature -> rejected, nothing written
        $bad = $body; $bad['amount']['value'] = '1.00';
        $this->postJson($path, $bad, $h + ['X-SIGNATURE' => $sign($body)])->assertStatus(401);
        $this->assertNull(BniBilling::firstWhere('trx_id', 'INV-1')->paid_at);

        $this->postJson($path, $body, $h + ['X-SIGNATURE' => $sign($body)])->assertOk()->assertJson(['responseCode' => '2005200']);
        $paidAt = BniBilling::firstWhere('trx_id', 'INV-1')->paid_at;
        $this->assertNotNull($paidAt);

        $this->postJson($path, $body, $h + ['X-SIGNATURE' => $sign($body)])->assertOk(); // replay
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
        $this->assertEquals($paidAt, BniBilling::firstWhere('trx_id', 'INV-1')->paid_at);
        $this->assertSame(1, DB::table('bni_callback_logs')->count());
    }

    public function test_bri_snap_va_signed_notify_marks_bill_paid_once_and_replay_is_noop(): void
    {
        [$priv, $pub] = $this->rsa();
        config(['bri.qris.public_key' => $pub]);
        DB::table('bri_clients')->insert(['client_id' => 'c1', 'client_secret' => 'bri-s3cret', 'tenant_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        $bill = BriVaPaymentLog::create(['tenant_id' => null, 'bri_va_number' => '   777770000000000001', 'amount' => '50000.00', 'status' => 'WAITING_PAYMENT']);
        Event::fake([BrivaPaymentNotified::class]);

        $ts = now()->format('Y-m-d\TH:i:sP');
        $token = $this->postJson('bri/snap/v1.0/access-token/b2b', ['grantType' => 'client_credentials'], [
            'X-CLIENT-KEY' => 'c1', 'X-TIMESTAMP' => $ts, 'X-SIGNATURE' => $this->asymSig($priv, 'c1', $ts),
        ])->assertOk()->json('accessToken');
        $this->assertNotEmpty($token);

        $path = '/bri/snap/v1.0/transfer-va/notify-payment-intrabank';
        $body = ['partnerServiceId' => '   77777', 'customerNo' => '0000000000001', 'virtualAccountNo' => '   777770000000000001',
            'paymentRequestId' => 'PAY-1', 'trxDateTime' => now()->toIso8601String(), 'additionalInfo' => ['paymentAmount' => '50000.00']];
        $sig = (new SnapSignature(['common' => []]))->generateSignature($path, 'POST', $token, 'bri-s3cret', json_encode($body), $ts);
        $h = ['Authorization' => "Bearer $token", 'X-TIMESTAMP' => $ts, 'X-SIGNATURE' => $sig, 'X-PARTNER-ID' => 'p', 'X-EXTERNAL-ID' => '123456789', 'CHANNEL-ID' => '95221'];

        $this->postJson($path, $body, ['X-SIGNATURE' => base64_encode('nope')] + $h)->assertStatus(401);
        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);

        $this->postJson($path, $body, $h)->assertOk()->assertJson(['responseCode' => '2003400']);
        $this->assertSame('PAID', $bill->fresh()->status);
        $paidAt = $bill->fresh()->paid_at;

        $this->postJson($path, $body, $h)->assertOk()->assertJson(['responseCode' => '2003400']); // replay
        $this->assertEquals($paidAt, $bill->fresh()->paid_at);
        Event::assertDispatchedTimes(BrivaPaymentNotified::class, 1);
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
