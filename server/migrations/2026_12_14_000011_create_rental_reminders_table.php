<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reminders already sent, one row per rental, kind and due time. The unique key is what makes
 * rentals:remind safe to run again: a reminder is claimed by inserting its row, and a moved
 * return time is a new due time that gets its own reminder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_reminders', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('rental_uuid', 36);
            $table->string('kind', 32);
            $table->timestamp('due_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['rental_uuid', 'kind', 'due_at']);
            $table->foreign('rental_uuid')->references('uuid')->on('rentals')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_reminders');
    }
};
