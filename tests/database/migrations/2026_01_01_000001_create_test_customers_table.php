<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Test-only: host table for laravel-database-encryption (encrypted columns as TEXT, per its README).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_customers', function (Blueprint $t) {
            $t->id();
            $t->text('email');
            $t->text('name');
            $t->timestamps();
        });
    }
};
