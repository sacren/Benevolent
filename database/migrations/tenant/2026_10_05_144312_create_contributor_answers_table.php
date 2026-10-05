<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a donor answered when asked for the occupation or employer missing from
 * their contributor row, and when it arrived (D-123).
 *
 * **Its own dated record, never a change to the contributor**, so what was
 * missing on a given day stays readable and a follow-up keeps its history. It
 * belongs to the contributor because the person supplies the information, not
 * the contribution. `declined` is a refusal, which supplies neither field; an
 * answer that gave one field leaves the other null (D-124). It holds the two
 * disclosures an answer may supply and nothing else (D-126).
 *
 * **The key to `contributors` restricts deletion**, as `contributions`' does
 * (D-103), so the erasure must delete a contributor's answers before the
 * contributor. Nothing here is legal advice.
 *
 * The index serves the list, which reads one contributor's answers in the
 * order they arrived. This migration creates and changes nothing (D-121).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contributor_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contributor_id')->constrained()->restrictOnDelete();
            $table->date('received_on');
            $table->boolean('declined');
            $table->string('occupation')->nullable();
            $table->string('employer')->nullable();
            $table->timestamps();

            $table->index(['contributor_id', 'received_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contributor_answers');
    }
};
