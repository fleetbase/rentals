<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rate plans: the prices a rentable vehicle is let at.
 *
 * Money columns are integer minor units in the row's currency. References to Fleet-Ops,
 * Ledger and core rows are indexed uuid columns without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_rate_plans', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('created_by_uuid', 36)->nullable()->index();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('currency', 3);
            $table->unsignedBigInteger('hourly_rate')->nullable();
            $table->unsignedBigInteger('daily_rate')->nullable();
            $table->unsignedBigInteger('weekly_rate')->nullable();
            $table->unsignedBigInteger('monthly_rate')->nullable();
            $table->unsignedInteger('included_distance_per_day')->nullable(); // null is unlimited
            $table->string('distance_unit', 2)->default('km');
            $table->unsignedBigInteger('excess_distance_rate')->nullable();
            $table->unsignedBigInteger('deposit_amount')->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0); // percent, exclusive of price
            $table->unsignedSmallInteger('grace_minutes')->nullable(); // null falls back to the setting
            $table->unsignedBigInteger('late_fee_per_hour')->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_rate_plans');
    }
};
