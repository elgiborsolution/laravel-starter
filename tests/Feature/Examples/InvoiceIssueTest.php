<?php

namespace Tests\Feature\Examples;

use App\Notifications\InvoiceIssued;
use ElgiborSolution\Attachments\Testing\AttachmentsFake;
use ElgiborSolution\Documents\Facades\Documents;
use ElgiborSolution\Documents\Support\SampleData;
use ElgiborSolution\Support\Numbering\Sequence;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelEmail\Testing\SendGridFake;
use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Testing\WhatsAppFake;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\Models\Order;
use Tests\TestCase;

/**
 * Canonical app flow: number from Sequence (laravel-support) -> PDF from laravel-documents -> stored privately
 * with laravel-attachments -> customer notified through the whatsapp / esolution-email notification channels.
 */
class InvoiceIssueTest extends TestCase
{
    private const FORMAT = 'INV/{YEAR}/{MONTH}/{SEQ:4}';

    public function test_issue_invoice_numbers_renders_stores_and_notifies(): void
    {
        $files = AttachmentsFake::fake();
        $wa = WhatsAppFake::fake();
        $mail = SendGridFake::fake();
        WhatsappAccount::factory()->default()->create(['tenant_id' => '1']);

        // A job or command has no request: name the tenant with runAs(). Sequence::next() must run in a transaction.
        $order = app(TenantResolver::class)->runAs('1', fn () => DB::transaction(function () {
            $number = Sequence::next(self::FORMAT, date: Carbon::parse('2026-12-27'));
            $order = Order::create(['invoice_no' => $number, 'amount' => '15540000.00']);

            $doc = Documents::make('invoice', ['number' => $number] + SampleData::for('invoice'));
            $this->assertStringStartsWith('%PDF', $doc->pdf());
            $doc->store($order, 'invoices');

            return $order;
        }));

        $this->assertSame('INV/2026/12/0001', $order->invoice_no);
        $files->assertStored('invoices');
        $pdf = $order->firstAttachment('invoices');
        $this->assertSame('1', $pdf->tenant_id);
        $this->assertSame('application/pdf', $pdf->mime);
        $this->assertSame('INV-2026-12-0001.pdf', $pdf->original_name);

        Notification::route('whatsapp', '0812-3456-7890')->route('esolution-email', 'ana@example.com')
            ->notify(new InvoiceIssued($order->invoice_no, '1'));

        $wa->assertNotificationSent(InvoiceIssued::class, '+6281234567890');
        $mail->assertNotificationSent(InvoiceIssued::class, 'ana@example.com');
    }

    public function test_sequence_is_gapless_and_per_tenant(): void
    {
        $date = Carbon::parse('2026-12-27');
        $tenants = app(TenantResolver::class);

        $numbers = $tenants->runAs('1', fn () => DB::transaction(function () use ($date) {
            $first = Sequence::next(self::FORMAT, date: $date);
            try {
                DB::transaction(function () use ($date) {
                    Sequence::next(self::FORMAT, date: $date); // 0002, released by the rollback below
                    throw new RuntimeException('posting failed');
                });
            } catch (RuntimeException) {
            }

            return [$first, Sequence::next(self::FORMAT, date: $date)];
        }));

        $this->assertSame(['INV/2026/12/0001', 'INV/2026/12/0002'], $numbers);
        $this->assertSame('INV/2026/12/0001', $tenants->runAs('2', fn () => DB::transaction(fn () => Sequence::next(self::FORMAT, date: $date))));
    }
}
