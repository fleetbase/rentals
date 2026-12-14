<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Damage: marks on a vehicle, found at a handover or recorded as already there.
 *
 * Money columns are integer minor units in the row's currency. References to Fleet-Ops,
 * Ledger and core rows are indexed uuid columns without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_damages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('created_by_uuid', 36)->nullable()->index();
            $table->char('rental_uuid', 36)->nullable()->index();
            $table->char('handover_uuid', 36)->nullable()->index();
            $table->char('vehicle_uuid', 36)->index();
            $table->string('area')->nullable();
            $table->text('description')->nullable();
            $table->string('severity', 20)->nullable();
            $table->boolean('pre_existing')->default(false);
            $table->unsignedBigInteger('estimated_cost')->nullable();
            $table->boolean('chargeable')->default(false);

            $table->foreign('rental_uuid')->references('uuid')->on('rentals')->nullOnDelete();
            $table->foreign('handover_uuid')->references('uuid')->on('rental_handovers')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_damages');
    }
};
