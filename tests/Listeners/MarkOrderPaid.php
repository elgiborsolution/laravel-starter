<?php

namespace Tests\Listeners;

use ESolution\BNIPayment\Events\BniBillingPaid;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

/** Stand-in for an app listener: queued, idempotent on the bank's transaction reference. */
class MarkOrderPaid implements ShouldQueue
{
    public static int $runs = 0;

    public function handle(BniBillingPaid $event): void
    {
        self::$runs++;
        DB::table('test_orders')->where('invoice_no', $event->billing->trx_id)->whereNull('paid_at')->update([
            'paid_amount' => $event->billing->payment_amount,
            'paid_reference' => $event->billing->payment_ntb,
            'paid_at' => now(),
        ]);
    }
}
