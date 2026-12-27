<?php

namespace App\Notifications;

use ESolution\LaravelEmail\Notifications\EmailMessage;
use ESolution\WhatsApp\Notifications\WhatsAppMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Example notification through the package channels: `whatsapp` (laravel-whatsapp-meta) and `esolution-email`
 * (laravel-email). Both send through the packages' own senders, so delivery status, webhooks and suppressions keep
 * working. Queued: no provider HTTP call in the request. Failures fire NotificationFailed with the package code.
 *
 * Send after the invoice is committed (a queued job could otherwise run before the row exists, or for a rolled-back
 * number): call notify() after DB::transaction() returns, or mark it ->afterCommit() when sent inside one.
 *
 *   $invoice = DB::transaction(fn () => Invoice::create([... 'number' => Sequence::next(...)]), 3);
 *   $customer->notify(new InvoiceIssued($invoice->number, $invoice->tenant_id));
 *   // inside a transaction: $customer->notify((new InvoiceIssued($number, $tenant))->afterCommit());
 *   Notification::route('whatsapp', '0812-3456-7890')->route('esolution-email', 'ana@example.com')->notify(...);
 */
class InvoiceIssued extends Notification implements ShouldQueue
{
    use Queueable;

    /** $tenant: the invoice's tenant. A queued job has no request, so the WhatsApp account is chosen from it. */
    public function __construct(public string $number, public ?string $tenant = null) {}

    public function via(object $notifiable): array
    {
        return ['whatsapp', 'esolution-email'];
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        // Business-initiated messages need a template approved in Meta (here `invoice_issued`, one body parameter).
        return WhatsAppMessage::template('invoice_issued', 'id', [
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $this->number]]],
        ])->tenant($this->tenant);
    }

    public function toEsolutionEmail(object $notifiable): EmailMessage
    {
        return (new EmailMessage)
            ->subject("Invoice {$this->number}")
            ->html('<p>Invoice <strong>'.e($this->number).'</strong> is ready.</p>') // escape your own HTML
            ->text("Invoice {$this->number} is ready.");
    }
}
