<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Test-only: stand-in for an app's own orders table (tests/Feature/Examples).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_orders', function (Blueprint $t) {
            $t->id();
            $t->string('invoice_no')->unique();
            $t->decimal('amount', 18, 2);
            $t->decimal('paid_amount', 18, 2)->nullable();
            $t->string('paid_reference')->nullable()->unique();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });
    }
};
