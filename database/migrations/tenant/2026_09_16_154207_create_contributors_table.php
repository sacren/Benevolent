<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sources a campaign received money from (D-101).
 *
 * A table of its own rather than columns on `supporters`, and with no key to
 * that table, because a contributor is not a supporter: `supporters.email` is
 * NOT NULL (D-8's identity), and somebody who pays by cheque may have no email;
 * and erasing a supporter must not reach a record a committee keeps for three
 * years (D-103). So a person who is both is two rows, entered apart.
 *
 * It lives in the tenant set for the reason every module's data does (D-1): a
 * campaign's donors are its own, and a central table would let one campaign
 * read another's (tests/Feature/CentralSchemaTest.php).
 *
 * **Name and mailing address are NOT NULL**: fec.gov's Recording receipts page
 * (read 2026-12-01) has a committee keep "Name and address of source" for
 * contributions "of any amount". **Employer and occupation are nullable**:
 * best efforts makes a missing answer lawful, which is also why "never asked"
 * and "refused" read alike here (D-101's accepted cost). Every text column is
 * a varchar(255), and the form that writes them in the next commit refuses
 * longer input before the database can, so a refused write never puts these
 * values into the log through a query's bindings (deferral 34's reading).
 * The mailing address is one line, as the owner types it. Nothing here is
 * legal advice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contributors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('mailing_address');
            $table->string('employer')->nullable();
            $table->string('occupation')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contributors');
    }
};
