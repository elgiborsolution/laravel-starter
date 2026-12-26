<?php

namespace Tests\Listeners;

use ElgiborSolution\Support\Payments\PaymentReceived;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

/**
 * Stand-in for an app listener: one queued listener for every bank (BNI/BRI paid events implement
 * PaymentReceived), idempotent on idempotencyKey(). Use only the getters: they are plain values captured when
 * the bill settled, so a queued run never re-reads package models.
 */
class MarkOrderPaid implements ShouldQueue
{
    public static int $runs = 0;

    public function handle(PaymentReceived $payment): void
    {
        self::$runs++;
        DB::table('test_orders')->where('invoice_no', $payment->reference())->whereNull('paid_at')->update([
            'paid_amount' => $payment->amount(),
            'paid_reference' => $payment->idempotencyKey(), // unique: a redelivered event cannot pay twice
            'paid_at' => $payment->paidAt(),
        ]);
    }
}
