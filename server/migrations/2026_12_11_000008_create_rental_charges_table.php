<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Charges: the lines a rental is billed for.
 *
 * Money columns are integer minor units in the row's currency. References to Fleet-Ops,
 * Ledger and core rows are indexed uuid columns without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_charges', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('created_by_uuid', 36)->nullable()->index();
            $table->char('rental_uuid', 36)->index();
            $table->string('type', 50);
            $table->string('description')->nullable();
            $table->decimal('quantity', 12, 3)->default(1);
            $table->bigInteger('unit_price')->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->bigInteger('amount')->default(0);
            $table->string('source', 20)->default('manual'); // system or manual
            $table->timestamp('waived_at')->nullable();
            $table->timestamp('invoiced_at')->nullable();

            $table->foreign('rental_uuid')->references('uuid')->on('rentals')->cascadeOnDelete();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_charges');
    }
};
