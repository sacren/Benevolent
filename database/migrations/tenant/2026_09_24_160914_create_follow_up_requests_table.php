<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The best-efforts follow-up requests a campaign made, each for one
 * contribution (D-113): recorded only, never sent.
 *
 * A request belongs to the contribution it asks about, because the rule counts
 * "30 days of receipt of the contribution", and one contribution may have
 * several ("at least one"). The method is a App\Donations\FollowUpMethod value.
 * Whether a pre-addressed envelope was enclosed is known only for a mailed
 * request, so it is null for the others. **The memorandum is free text about a
 * real person**, a new home of one: required for a telephone request ("Requests
 * made by telephone must be documented in a memorandum"), optional otherwise.
 *
 * **The key to `contributions` restricts deletion**, as the key from
 * `contributions` to `contributors` does (D-103): "Committees must retain
 * records of follow-up requests" (fec.gov, best-efforts-document-receipts,
 * read 2026-12-15), so a contribution cannot be deleted from under its
 * requests. No route deletes either today. Nothing here is legal advice.
 *
 * The index serves the list, which reads one contribution's requests in the
 * order they were made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('follow_up_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contribution_id')->constrained()->restrictOnDelete();
            $table->date('requested_on');
            $table->string('method');
            $table->boolean('envelope_enclosed')->nullable();
            $table->text('memo')->nullable();
            $table->timestamps();

            $table->index(['contribution_id', 'requested_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_up_requests');
    }
};
