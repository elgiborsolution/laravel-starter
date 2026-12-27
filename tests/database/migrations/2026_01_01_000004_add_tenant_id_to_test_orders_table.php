<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Test-only: tenant key on the stand-in orders table (laravel-attachments reads `tenant_id`).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('test_orders', function (Blueprint $t) {
            $t->string('tenant_id', 64)->nullable()->index();
        });
    }
};
