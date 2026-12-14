<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Counters: the next rental number for each company. The row is locked while a number is
 * taken, so numbers are sequential and never repeat. The prefix lives in the settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_counters', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('company_uuid', 36)->unique();
            $table->unsignedBigInteger('next_number')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_counters');
    }
};
