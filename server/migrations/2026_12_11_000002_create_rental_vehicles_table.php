<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rental fleet: the Fleet-Ops vehicles a company rents out, one row per vehicle. Booking a vehicle locks its row here.
 *
 * Money columns are integer minor units in the row's currency. References to Fleet-Ops,
 * Ledger and core rows are indexed uuid columns without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_vehicles', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('created_by_uuid', 36)->nullable()->index();
            $table->char('vehicle_uuid', 36);
            $table->string('class')->nullable()->index();
            $table->char('rate_plan_uuid', 36)->nullable()->index();
            $table->boolean('active')->default(true)->index();
            $table->text('notes')->nullable();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['company_uuid', 'vehicle_uuid']);
            $table->foreign('rate_plan_uuid')->references('uuid')->on('rental_rate_plans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_vehicles');
    }
};
