<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rentals: one hire of one vehicle to one customer, from quote to closed.
 *
 * Money columns are integer minor units in the row's currency. References to Fleet-Ops,
 * Ledger and core rows are indexed uuid columns without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rentals', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('created_by_uuid', 36)->nullable()->index();
            $table->string('number', 50)->nullable();
            $table->string('status', 20)->default('quote')->index();
            $table->string('kind', 20)->default('rental');
            $table->char('customer_uuid', 36)->nullable()->index();
            $table->string('customer_type')->nullable();
            $table->char('renter_profile_uuid', 36)->nullable()->index();
            $table->char('vehicle_uuid', 36)->nullable()->index();
            $table->char('rate_plan_uuid', 36)->nullable()->index();
            $table->json('rates')->nullable(); // snapshot of the rate plan at confirmation
            $table->timestamp('pickup_at')->nullable()->index();
            $table->timestamp('return_due_at')->nullable()->index();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->char('pickup_place_uuid', 36)->nullable();
            $table->char('return_place_uuid', 36)->nullable();
            $table->unsignedInteger('included_distance')->nullable();
            $table->string('currency', 3)->nullable();
            $table->unsignedBigInteger('estimated_total')->default(0);
            $table->bigInteger('total')->default(0);
            $table->unsignedBigInteger('deposit_amount')->default(0);
            $table->string('deposit_status', 20)->nullable();
            $table->string('deposit_method', 50)->nullable();
            $table->timestamp('deposit_refund_due_at')->nullable();
            $table->char('invoice_uuid', 36)->nullable()->index();
            $table->char('agreement_file_uuid', 36)->nullable();
            $table->string('external_contract_ref')->nullable();
            $table->json('terms')->nullable(); // snapshot of the agreement terms
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();

            $table->unique(['company_uuid', 'number']);
            $table->foreign('renter_profile_uuid')->references('uuid')->on('rental_renter_profiles')->nullOnDelete();
            $table->foreign('rate_plan_uuid')->references('uuid')->on('rental_rate_plans')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rentals');
    }
};
