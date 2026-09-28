<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reports a campaign filed (D-116): each one's type, its close of books
 * and its filing date, and nothing else. It names no person.
 *
 * Which contributions a filing covers is computed, not stored
 * (App\Donations\RecordRetention): "A reporting period always begins the day
 * after the closing date of the last report filed" (fec.gov, 2026 quarterly
 * filers, read 2026-12-21). **The close of books is unique**, because two
 * filings closing on one day would leave it ambiguous which of them a
 * contribution relates to, and so from which filing date its three years run.
 * The unique index also serves the list, which reads the filings in
 * close-of-books order. Nothing here is legal advice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_filings', function (Blueprint $table) {
            $table->id();
            $table->string('report_type');
            $table->date('close_of_books')->unique();
            $table->date('filed_on');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_filings');
    }
};
