<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money a campaign received, each row from one contributor (D-101).
 *
 * The amount is whole cents, so the itemization boundary ($200, which a
 * contribution must exceed) is an integer comparison. The date of receipt
 * decides the election cycle. Nothing here names a person: the contributor
 * does.
 *
 * **The key to `contributors` restricts deletion (D-103).** A contributor with
 * contributions cannot be deleted, so the source's name and address cannot go
 * while a record of their money remains; a contributor with none can. Erasure
 * of a contributor is deferral 37, triggered by the first report filing the
 * product records, because a committee keeps these records "for three years
 * from the filing date of the report to which they relate" (fec.gov, Keeping
 * records, read 2026-12-01). Nothing here is legal advice.
 *
 * The index serves the aggregate, which reads one source's contributions in
 * order of receipt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contributor_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('amount_cents');
            $table->date('received_on');
            $table->timestamps();

            $table->index(['contributor_id', 'received_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contributions');
    }
};
