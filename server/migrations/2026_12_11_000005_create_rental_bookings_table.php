<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bookings: the time a vehicle is held, by a rental or by a manual block. Overlap is checked against this table.
 *
 * Money columns are integer minor units in the row's currency. References to Fleet-Ops,
 * Ledger and core rows are indexed uuid columns without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_bookings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('created_by_uuid', 36)->nullable()->index();
            $table->char('vehicle_uuid', 36);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('kind', 20)->default('rental'); // rental or block
            $table->string('status', 20)->default('held'); // held, active, released
            $table->char('rental_uuid', 36)->nullable()->index();
            $table->string('reason')->nullable();

            $table->index(['vehicle_uuid', 'status', 'starts_at', 'ends_at']);
            $table->foreign('rental_uuid')->references('uuid')->on('rentals')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_bookings');
    }
};
