<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Handovers: the check-out and check-in records of a rental.
 *
 * Money columns are integer minor units in the row's currency. References to Fleet-Ops,
 * Ledger and core rows are indexed uuid columns without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_handovers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('created_by_uuid', 36)->nullable()->index();
            $table->char('rental_uuid', 36)->index();
            $table->string('kind', 20); // check_out or check_in
            $table->timestamp('performed_at')->nullable();
            $table->char('performed_by_uuid', 36)->nullable();
            $table->unsignedBigInteger('odometer')->nullable();
            $table->unsignedTinyInteger('fuel_level')->nullable(); // percent
            $table->json('checklist')->nullable();
            $table->text('notes')->nullable();
            $table->char('customer_signature_file_uuid', 36)->nullable();
            $table->char('staff_signature_file_uuid', 36)->nullable();
            $table->string('signer_name')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->json('signature_evidence')->nullable(); // IP, user agent, document hash

            $table->foreign('rental_uuid')->references('uuid')->on('rentals')->cascadeOnDelete();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_handovers');
    }
};
