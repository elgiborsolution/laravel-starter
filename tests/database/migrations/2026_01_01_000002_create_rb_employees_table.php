<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Test-only: host table behind a form-builder data source; secret_salary must never reach reports.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rb_employees', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('dept');
            $t->string('secret_salary');
            $t->decimal('amount_exact', 24, 2)->nullable();
            $t->decimal('cost', 12, 2)->nullable();
            $t->timestamps();
        });
    }
};
