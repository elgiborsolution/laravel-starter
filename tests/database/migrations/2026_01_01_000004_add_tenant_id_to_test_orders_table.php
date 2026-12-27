<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Test-only: the stand-in orders table becomes multi-tenant. Document numbers repeat across tenants
// (each tenant has its own Sequence series), so the number is unique per tenant, and tenant_id is NOT NULL
// (NULLs are distinct in a unique index, which would allow duplicates). Single-tenant apps: unique(number).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('test_orders', function (Blueprint $t) {
            $t->string('tenant_id', 64)->default('');
        });
        Schema::table('test_orders', function (Blueprint $t) {
            $t->dropUnique(['invoice_no']);
            $t->unique(['tenant_id', 'invoice_no']);
        });
    }
};
