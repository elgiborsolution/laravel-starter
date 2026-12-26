<?php

namespace Tests\Feature;

use ESolution\BCAPayment\Exceptions\BcaException;
use ESolution\BCAPayment\Exceptions\BcaRequestException;
use ESolution\BCAPayment\Facades\Bca;
use ESolution\BCAPayment\Testing\BcaFake;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * laravel-payment-bca is an outbound SNAP client only (README: no HTTP routes, no inbound callbacks).
 * BcaFake verifies the token RSA signature and the HMAC transaction signatures (401 otherwise), so a
 * successful response code proves the request was signed correctly.
 */
class BcaPaymentTest extends TestCase
{
    private const VA = ['partnerServiceId' => '12345', 'customerNo' => '0000000001', 'virtualAccountNo' => '123450000000001', 'channelCode' => 6011];

    private const AMT = ['value' => '10000.00', 'currency' => 'IDR'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['bca.base_url' => 'https://bca.test', 'bca.debug' => false, 'bca.retry_times' => 1]);
    }

    private function payment(string $id): array
    {
        return self::VA + ['paymentRequestId' => $id, 'virtualAccountName' => 'ANN', 'flagAdvise' => 'N', 'paidAmount' => self::AMT, 'totalAmount' => self::AMT];
    }

    public function test_token_inquiry_payment_status_flow_is_signed(): void
    {
        $bca = BcaFake::fake();

        $this->assertSame('2002400', Bca::inquiry(self::VA + ['inquiryRequestId' => 'INQ-1', 'amount' => self::AMT])['responseCode']);
        $this->assertSame('2002500', Bca::payment($this->payment('PAY-1'))['responseCode']);
        $this->assertSame('2002600', Bca::paymentStatus(self::VA + ['inquiryRequestId' => 'INQ-1'])['responseCode']);

        $bca->assertInquirySent(fn (array $body) => $body['inquiryRequestId'] === 'INQ-1');
        $bca->assertPaymentSent(fn (array $body, Request $r) => $body['paidAmount']['value'] === '10000.00' && $r->header('X-PARTNER-ID')[0] === config('bca.partner_id'));
        $bca->assertStatusChecked();
        $tokens = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/access-token/b2b'));
        $this->assertCount(1, $tokens, 'token cached across calls');
        $this->assertSame(config('bca.client_id'), $tokens->first()[0]->header('X-CLIENT-KEY')[0]);
        Http::assertSentCount(4);
    }

    public function test_status_path_v2_routes_to_v2_url(): void
    {
        config(['bca.status_path' => '/openapi/v2.0/transfer-va/status']);
        $bca = BcaFake::fake();

        Bca::paymentStatus(self::VA + ['inquiryRequestId' => 'INQ-2']);
        $bca->assertStatusChecked(fn (array $body, Request $r) => $r->url() === 'https://bca.test/openapi/v2.0/transfer-va/status');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/v1.0/transfer-va/status'));
    }

    public function test_payment_rejects_invalid_external_id_override_and_is_never_retried(): void
    {
        config(['bca.retry_times' => 3]);
        $bca = BcaFake::fake();

        // (a) invalid override is rejected, not rewritten (BCA per-day uniqueness): nothing sent
        try {
            Bca::payment($this->payment('P2'), ['X-EXTERNAL-ID' => 'ABC-123']);
            $this->fail('invalid X-EXTERNAL-ID override was not rejected');
        } catch (BcaException $e) { // base class of BcaRequestException
        }
        $bca->assertPaymentSentTimes(0);

        // (b) valid numeric override is sent verbatim; (c) a failed payment is never retried
        $bca->failNext('payment', 500);
        try {
            Bca::payment($this->payment('P2'), ['X-EXTERNAL-ID' => '202612260001']);
            $this->fail('expected BcaRequestException on HTTP 500');
        } catch (BcaRequestException $e) {
        }
        $bca->assertPaymentSentTimes(1);
        $bca->assertPaymentSent(fn (array $body, Request $r) => $r->header('X-EXTERNAL-ID')[0] === '202612260001');
    }

    public function test_token_connection_error_is_wrapped_as_outcome_unknown(): void
    {
        BcaFake::fake()->failNext('token', new ConnectionException('timeout'));
        try {
            Bca::inquiry(self::VA + ['inquiryRequestId' => 'I3', 'amount' => ['value' => '1.00', 'currency' => 'IDR']]);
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
