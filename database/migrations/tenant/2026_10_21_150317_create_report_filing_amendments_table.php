<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The days a report already recorded was filed again to amend it (D-158).
 *
 * **Each row holds one day, and the filing it amends keeps its own three
 * values**, so whatever reads a filing goes on reading the first one. It does
 * not say what was amended, names no owner and holds no free text, which would
 * be a new home of a person.
 *
 * **One day is held once for a filing**, so a form sent twice records one. The
 * index that refuses the second also serves whatever reads one filing's
 * amended reports in the order they were filed.
 *
 * **The key to `report_filings` restricts deletion**, as
 * `report_filing_corrections`' does. Nothing here is legal advice.
 *
 * This migration creates and changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_filing_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_filing_id')->constrained()->restrictOnDelete();
            $table->date('filed_on');
            $table->timestamps();

            $table->unique(['report_filing_id', 'filed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_filing_amendments');
    }
};
