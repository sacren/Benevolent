<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The amount and the date of receipt a contribution held until an owner put
 * them right (D-140).
 *
 * **Each row holds the values it replaced**, both of them whichever was wrong,
 * and the contribution's own columns hold the right ones, so whatever reads a
 * contribution reads what stands. The first row is therefore what was first
 * typed, and `created_at` is the day of the correction. It names no owner
 * (D-145) and holds no free text, which would be a new home of a person.
 *
 * **The key to `contributions` restricts deletion**, as `follow_up_requests`'
 * does, so the erasure must delete a contribution's corrections before the
 * contribution. Nothing here is legal advice.
 *
 * The index serves the list, which reads one contribution's corrections in the
 * order they were made. This migration creates and changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contribution_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contribution_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('amount_cents');
            $table->date('received_on');
            $table->timestamps();

            $table->index(['contribution_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contribution_corrections');
    }
};
