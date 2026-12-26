<?php

namespace Tests\Feature;

use ESolution\BCAPayment\BcaManager;
use ESolution\BCAPayment\Exceptions\BcaException;
use ESolution\BCAPayment\Exceptions\BcaRequestException;
use ESolution\BCAPayment\Facades\Bca;
use ESolution\BCAPayment\Support\Signature\SymmetricSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** laravel-payment-bca 2.1 is an outbound SNAP client only (README: no HTTP routes, no inbound callbacks). */
class BcaPaymentTest extends TestCase
{
    private string $pub;

    protected function setUp(): void
    {
        parent::setUp();
        $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($k, $priv);
        $this->pub = openssl_pkey_get_details($k)['key'];
        config(['bca.base_url' => 'https://bca.test', 'bca.debug' => false, 'bca.client_id' => 'cid', 'bca.client_secret' => 'bca-secret',
            'bca.private_key' => $priv, 'bca.channel_id' => '95231', 'bca.partner_id' => '12345', 'bca.retry_times' => 1]);
        app()->forgetInstance(BcaManager::class);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('bca');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance(BcaManager::class);
    }

    private function fake(array $extra = []): void
    {
        Http::fake($extra + [
            'bca.test/openapi/v1.0/access-token/b2b' => Http::response(['responseCode' => '2007300', 'accessToken' => 'TOKEN123', 'expiresIn' => 900]),
            'bca.test/openapi/v1.0/transfer-va/inquiry' => Http::response(['responseCode' => '2002400', 'virtualAccountData' => ['totalAmount' => ['value' => '10000.00']]]),
            'bca.test/openapi/v1.0/transfer-va/payment' => Http::response(['responseCode' => '2002500']),
            'bca.test/openapi/v*.0/transfer-va/status' => Http::response(['responseCode' => '2002600']),
        ]);
    }

    private function assertSymmetricSignature(Request $r): void
    {
        foreach (['X-SIGNATURE', 'X-TIMESTAMP', 'X-PARTNER-ID', 'X-EXTERNAL-ID', 'CHANNEL-ID'] as $h) {
            $this->assertTrue($r->hasHeader($h), "missing $h on ".$r->url());
        }
        $this->assertSame('12345', $r->header('X-PARTNER-ID')[0]);
        $this->assertSame('Bearer TOKEN123', $r->header('Authorization')[0]);
        $path = parse_url($r->url(), PHP_URL_PATH);
        $str = 'POST:'.$path.':TOKEN123:'.strtolower(hash('sha256', $r->body())).':'.$r->header('X-TIMESTAMP')[0];
        $this->assertTrue(hash_equals(SymmetricSignature::sign('bca-secret', $str), $r->header('X-SIGNATURE')[0]), "bad signature on $path");
    }

    public function test_token_inquiry_payment_status_flow_is_signed(): void
    {
        $this->fake();
        $va = ['partnerServiceId' => '12345', 'customerNo' => '0000000001', 'virtualAccountNo' => '123450000000001', 'channelCode' => 6011];
        $amt = ['value' => '10000.00', 'currency' => 'IDR'];

        $this->assertSame('2002400', Bca::inquiry($va + ['inquiryRequestId' => 'INQ-1', 'amount' => $amt])['responseCode']);
        $this->assertSame('2002500', Bca::payment($va + ['paymentRequestId' => 'PAY-1', 'virtualAccountName' => 'ANN', 'flagAdvise' => 'N', 'paidAmount' => $amt, 'totalAmount' => $amt])['responseCode']);
        $this->assertSame('2002600', Bca::paymentStatus($va + ['inquiryRequestId' => 'INQ-1'])['responseCode']);

        $tokenCalls = 0;
        foreach (Http::recorded() as [$r]) {
            if (str_ends_with($r->url(), '/access-token/b2b')) {
                $tokenCalls++;
                $sig = base64_decode($r->header('X-SIGNATURE')[0]);
                $this->assertSame(1, openssl_verify('cid|'.$r->header('X-TIMESTAMP')[0], $sig, $this->pub, OPENSSL_ALGO_SHA256), 'token RSA signature');
                $this->assertSame('cid', $r->header('X-CLIENT-KEY')[0]);
            } else {
                $this->assertSymmetricSignature($r);
            }
        }
        $this->assertSame(1, $tokenCalls, 'token cached across calls');
        Http::assertSentCount(4);
    }

    public function test_status_path_v2_routes_to_v2_url(): void
    {
        config(['bca.status_path' => '/openapi/v2.0/transfer-va/status']);
        app()->forgetInstance(BcaManager::class);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('bca');
        $this->fake();

        Bca::paymentStatus(['partnerServiceId' => '12345', 'customerNo' => '0000000001', 'virtualAccountNo' => '123450000000001', 'inquiryRequestId' => 'INQ-2']);
        Http::assertSent(fn ($r) => $r->url() === 'https://bca.test/openapi/v2.0/transfer-va/status');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/v1.0/transfer-va/status'));
    }

    public function test_payment_rejects_invalid_external_id_override_and_is_never_retried(): void
    {
        config(['bca.retry_times' => 3]);
        app()->forgetInstance(BcaManager::class);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('bca');
        $this->fake(['bca.test/openapi/v1.0/transfer-va/payment' => Http::response(['responseCode' => '5002500'], 500)]);
        $pay = ['partnerServiceId' => '12345', 'customerNo' => '0000000001', 'virtualAccountNo' => '123450000000001', 'paymentRequestId' => 'P2', 'channelCode' => 6011,
            'virtualAccountName' => 'ANN', 'flagAdvise' => 'N', 'paidAmount' => ['value' => '1.00', 'currency' => 'IDR'], 'totalAmount' => ['value' => '1.00', 'currency' => 'IDR']];
        $payments = fn () => collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/payment'));

        // (a) invalid override is rejected, not rewritten (BCA per-day uniqueness): nothing sent
        try {
            Bca::payment($pay, ['X-EXTERNAL-ID' => 'ABC-123']);
            $this->fail('invalid X-EXTERNAL-ID override was not rejected');
        } catch (BcaException $e) { // base class of BcaRequestException
        }
        $this->assertCount(0, $payments(), 'payment sent despite invalid X-EXTERNAL-ID');

        // (b) valid numeric override is sent verbatim; (c) a failed payment is never retried
        try {
            Bca::payment($pay, ['X-EXTERNAL-ID' => '202612260001']);
            $this->fail('expected BcaRequestException on HTTP 500');
        } catch (BcaRequestException $e) {
        }
        $this->assertCount(1, $payments(), 'payment must be sent once and never retried');
        $this->assertSame('202612260001', $payments()->first()[0]->header('X-EXTERNAL-ID')[0]);
    }

    public function test_token_connection_error_is_wrapped_as_outcome_unknown(): void
    {
        Http::fake(['bca.test/*' => fn () => throw new ConnectionException('timeout')]);
        try {
            Bca::inquiry(['partnerServiceId' => '12345', 'customerNo' => '0000000001', 'virtualAccountNo' => '123450000000001', 'inquiryRequestId' => 'I3',
                'channelCode' => 6011, 'amount' => ['value' => '1.00', 'currency' => 'IDR']]);
            $this->fail('expected an exception');
        } catch (\Throwable $e) {
            $this->assertInstanceOf(BcaRequestException::class, $e, 'raw '.get_class($e).' escaped (CHANGELOG 2.0.0: connection errors are wrapped)');
        }
    }

    public function test_package_registers_no_routes(): void
    {
        $bca = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains(strtolower($r->uri()), 'bca')
            || str_contains((string) $r->getActionName(), 'BCAPayment'));
        $this->assertCount(0, $bca, 'README says laravel-payment-bca exposes no routes; RouteSurfaceTest needs no allow-list entry');
    }
}
