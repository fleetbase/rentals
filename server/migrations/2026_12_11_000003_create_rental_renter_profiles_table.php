<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Renter profiles: licence and identity details for a Fleet-Ops contact. Restricted, and purged after the retention period.
 *
 * Money columns are integer minor units in the row's currency. References to Fleet-Ops,
 * Ledger and core rows are indexed uuid columns without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_renter_profiles', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('created_by_uuid', 36)->nullable()->index();
            $table->char('contact_uuid', 36);
            $table->string('licence_number')->nullable();
            $table->string('licence_country', 2)->nullable();
            $table->string('licence_class')->nullable();
            $table->date('licence_expires_at')->nullable()->index();
            $table->date('date_of_birth')->nullable();
            $table->string('id_document_type')->nullable();
            $table->text('id_number')->nullable(); // encrypted by the model
            $table->timestamp('verified_at')->nullable();
            $table->char('verified_by_uuid', 36)->nullable();
            $table->timestamp('purge_after')->nullable()->index();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['company_uuid', 'contact_uuid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_renter_profiles');
    }
};
