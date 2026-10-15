<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The type, the close of books and the filing date a report filing held until
 * an owner put them right (D-150).
 *
 * **Each row holds the values it replaced**, all three whichever was wrong,
 * and the filing's own columns hold the right ones, so whatever reads a filing
 * reads what stands. The first row is therefore what was first typed, and
 * `created_at` is the day of the correction. It names no owner and holds no
 * free text, which would be a new home of a person.
 *
 * **The close of books is not unique here**, unlike in `report_filings`: once
 * one is put right another filing may take it, and both are then true of
 * their own day.
 *
 * **The key to `report_filings` restricts deletion**, as
 * `contribution_corrections`' does. Nothing here is legal advice.
 *
 * The index serves whatever reads one filing's corrections in the order they
 * were made. This migration creates and changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_filing_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_filing_id')->constrained()->restrictOnDelete();
            $table->string('report_type');
            $table->date('close_of_books');
            $table->date('filed_on');
            $table->timestamps();

            $table->index(['report_filing_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_filing_corrections');
    }
};
