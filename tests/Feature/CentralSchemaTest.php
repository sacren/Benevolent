<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

test('the central database carries the platform infrastructure tables and nothing else', function (): void {
    // What the central database is *for*: the campaign registry, plus the shared
    // web infrastructure that is platform-owned rather than campaign-owned.
    // Sessions in particular stay here deliberately (see L-7) -- they are not
    // operator identity, so they do not follow operators into a campaign.
    //
    // **The list is exact, and that is the half of this test that guards
    // anything.** The absence tests below each name one campaign table, which
    // makes them a denylist: a central table nobody thought to name passes every
    // one of them. That gap stayed invisible while every module's data was
    // obviously a campaign's own. Congressional district reference data was the
    // first that was not -- public, and identical for every campaign -- so
    // putting it centrally was a genuine option (D-34) rather than a misfiling,
    // and nothing here would have noticed it arrive. D-34 resolved that it ships
    // with the code rather than in any database, so the central database still
    // holds only what the platform needs to find campaigns and run itself.
    //
    // So a new central table turns this red whatever it holds, and the fix is to
    // add it to this list in the same commit that argues why it belongs
    // centrally -- which is the moment DEC-1's boundary moves, if it ever does.
    // Counting central routes cannot do this job: deferral 1 counts routes
    // because its cost is routes to pin to the central host, and a table adds
    // nothing to that bill.
    //
    // Schema-qualified and not filtered by schema, so a table filed into some
    // other schema shows up as well. The framework's listing leaves out
    // PostgreSQL's own schemas, which is also where temporary tables live.
    //
    // **`provider_messages` is the first table here that holds per-send data,
    // and this is the commit where DEC-1's boundary moves (D-86).** A notice
    // from the mail provider arrives on the central host naming one message by
    // the provider's id and nothing else that joins, so which campaign sent it
    // has to be answerable before any campaign is entered. The alternative is
    // asking every campaign for every notice -- measured at about 18 ms a
    // campaign against 0.5 ms for one lookup here, and paid in full by every
    // notice that matches nothing -- which criterion 7 forbids because it
    // enters every campaign each time. What makes it acceptable centrally is
    // what it does not hold: a provider id and a campaign id, no address, no
    // supporter and no blast, with the copy the id names kept inside the
    // campaign where an erasure reaches it. Deleting a campaign cascades to
    // its rows.
    expect(Schema::getTableListing())->toEqualCanonicalizing([
        'public.cache',
        'public.cache_locks',
        'public.domains',
        'public.failed_jobs',
        'public.job_batches',
        'public.jobs',
        'public.migrations',
        'public.provider_messages',
        'public.sessions',
        'public.tenants',
    ]);
});

test('the central database does not carry operator identity or credentials', function (): void {
    // The endpoint of D-1, stated as schema: an operator exists only inside a
    // campaign. There is no central `users` table for one to live in, and that
    // absence subsumes the narrower claims -- no central password reset tokens,
    // no central passkeys, and no two-factor columns, because there is no table
    // left to hang them on.
    //
    // All of these were duplicated into both migration sets on purpose while
    // authentication moved into campaign context, so that no commit was ever
    // red. This asserts the duplication is now fully undone on the central side.
    expect(Schema::hasTable('users'))->toBeFalse()
        ->and(Schema::hasTable('password_reset_tokens'))->toBeFalse()
        ->and(Schema::hasTable('passkeys'))->toBeFalse();
});

test('the central database does not carry an audit trail', function (): void {
    // An audit entry describes something that happened inside one campaign, so
    // it belongs in that campaign's database. A central audit_entries table
    // would pool every campaign's history into one place -- the inverse of the
    // isolation this platform is built on, and undetectable from inside any
    // single campaign, because a shared history table looks exactly like a
    // working audit trail until someone reads another campaign's out of it.
    //
    // This assertion lives in this suite rather than beside the rest of the
    // audit-trail tests for a reason worth keeping. Tests in the campaign suite
    // run against a central database the harness rebuilds only when it is
    // missing, so a migration misfiled into the central set is never applied
    // during that suite and the same assertion holds there unconditionally --
    // it passes whether or not the claim is true. This suite migrates central
    // per test, so misfiling the migration turns this red.
    //
    // Not a hypothetical filing error, either: it is the default. The obvious
    // package for this step publishes its migration to database/migrations/
    // through Spatie's package tools, so adopting one and following its install
    // instructions lands the table here.
    expect(Schema::hasTable('audit_entries'))->toBeFalse();
});

test('the central database does not carry a supporter list', function (): void {
    // The same claim as the trail's above, for the first product data this
    // platform holds -- and the version of the mistake with the most at stake,
    // because a supporter is a member of the public rather than someone who
    // works here. A central supporters table would pool every campaign's people
    // into one place, and would look exactly like a working list from inside any
    // single campaign right up until someone read another campaign's out of it.
    //
    // It lives in this suite for the reason the trail's does: the campaign suite
    // rebuilds the central schema only when it is missing, so the same line
    // there would hold whether or not it were true. This suite migrates central
    // per test, so a migration written into database/migrations/ instead of
    // database/migrations/tenant/ turns this red.
    expect(Schema::hasTable('supporters'))->toBeFalse();
});

test('the central database does not carry a campaign\'s blasts', function (): void {
    // The same claim again for the first thing this platform does that leaves
    // it -- and the one where a reader would most reasonably guess wrong, since
    // "sent mail" sounds like platform infrastructure and the `jobs` and
    // `failed_jobs` tables beside it genuinely are. A central blasts table would
    // let a reader of one campaign see what another campaign said to its
    // supporters, in the campaign's own name.
    //
    // It lives in this suite for the reason the trail's and the list's do: the
    // campaign suite rebuilds the central schema only when it is missing, so the
    // same line there would hold whether or not it were true (L-18). This suite
    // migrates central per test, so a migration written into
    // database/migrations/ instead of database/migrations/tenant/ turns this
    // red -- measured, not assumed.
    //
    // **What this line is worth was measured, and it is worth less than the two
    // above it.** Misfiling the blasts migration as it actually stands does not
    // reach this assertion at all: the table carries a foreign key to `users`,
    // which exists only inside a campaign, so the migration dies centrally with
    // `relation "users" does not exist` and every test in this file errors
    // before asserting anything. Dropping that key and misfiling the migration
    // then turns *this* line, and only this line, red. So today it is the second
    // catch rather than the first, which is the same relationship
    // `supporter_imports` has -- and that table has no assertion here at all.
    //
    // Kept anyway, and the reason is the future rather than the present: the
    // foreign key is protection this table happens to have, not a property of
    // being campaign-scoped, so should `operator_id` ever lose its constraint
    // the misfiling would reach the assertions. Since the first test's list
    // became exact it would be caught there as well -- as every misfiled table
    // that migrates is -- so this line is no longer what is left. What it still
    // adds is a failure that names the table and says why it must not be
    // central, which a difference between two lists of table names does not.
    // It costs one line.
    expect(Schema::hasTable('blasts'))->toBeFalse();
});

test('the central database does not carry who a campaign has written to', function (): void {
    // The sharpest form of the claim above, because these rows *are* the list of
    // members of the public a campaign contacted -- pooled centrally, they would
    // let a reader of one campaign learn which people another campaign wrote to,
    // which is the one thing DEC-1's physical separation exists to make
    // impossible.
    //
    // Same suite, same reason (L-18): the campaign suite rebuilds the central
    // schema only when it is missing, so this line there would hold whether or
    // not it were true. This one migrates central per test.
    //
    // **Its worth was measured before it was believed, and it is the weakest of
    // the four -- for a reason the blasts line above already records against
    // itself.** `blast_recipients` carries foreign keys to `blasts` and
    // `supporters`, neither of which exists centrally, so misfiling this
    // migration kills it on the first of those and errors every test in this
    // file before an assertion runs. Only with both keys dropped does this line
    // report, alongside the exact list in the first test. Kept for the same
    // reason: the keys are protection this table happens to have rather than a
    // property of being campaign-scoped, and a failure naming this table says
    // what went wrong in a way the list's difference does not.
    expect(Schema::hasTable('blast_recipients'))->toBeFalse();
});

test('the central database does not carry a campaign\'s segments', function (): void {
    // The same claim again, for the module whose mistake has its own flavour: a
    // segment stores a *rule*, a rule looks like configuration rather than like
    // data, and configuration sounds central. It is not. "Everyone in 902" names
    // a different set of human beings in every campaign, so a central segments
    // table would be one row read by campaigns that share nothing but a
    // postcode -- and each of them would be able to see, and edit, the aim
    // another campaign takes at its own supporters.
    //
    // Same suite, same reason (L-18): the campaign suite rebuilds the central
    // schema only when it is missing, so this line there would hold whether or
    // not it were true. This suite migrates central per test.
    //
    // **This is the second catch rather than the first, and it is said here
    // rather than left for a reader to assume.** `segments` carries a foreign
    // key to `users`, which exists only inside a campaign, so misfiling the
    // migration as it stands kills it centrally with `relation "users" does not
    // exist` and errors every test in this file before an assertion runs.
    // Dropping that key and misfiling then turns this line, and only this line,
    // red -- measured both ways rather than inherited from the `blasts` line
    // above, which is in the same position for the same reason.
    //
    // Kept for the reason that line is: the foreign key is protection this table
    // happens to have rather than a property of being campaign-scoped. Should
    // `operator_id` ever lose its constraint, the misfiling reaches this line --
    // and the exact list in the first test, which catches every misfiled table
    // that migrates -- and this is the one of the two that says which mistake
    // was made.
    expect(Schema::hasTable('segments'))->toBeFalse();
});

test('the central database does not carry who a campaign admitted', function (): void {
    // The same claim once more, for the first table this platform holds about
    // the people who *run* a campaign rather than the people it writes to. A
    // central invitations table would pool every campaign's staff addresses
    // into one place and, worse than the tables above, would put the
    // credential that admits somebody to a campaign in a database shared with
    // every other campaign -- which is the exact property D-53's Axis 1 chose a
    // stored per-campaign row for, undone by a filing mistake.
    //
    // **This is the first of these lines that is the *first* catch rather than
    // the second, and the difference is measured.** `blasts`, `blast_recipients`
    // and `segments` each carry a foreign key to a table that exists only
    // inside a campaign, so misfiling any of their migrations kills it
    // centrally with `relation "users" does not exist` and errors every test in
    // this file before an assertion runs -- which those three lines say about
    // themselves. `operator_invitations` has no foreign key at all, by the
    // argument its own migration makes: the record has to outlive the operator
    // it names, so there is nothing to constrain it to. So a misfiling of this
    // one migrates cleanly and is reported here, by name, alongside the
    // difference in the first test's exact list.
    expect(Schema::hasTable('operator_invitations'))->toBeFalse();
});

test('the central database does not carry a campaign\'s contributors or their contributions', function (): void {
    // A committee's record of the money it received, and of the people it came
    // from, with their mailing addresses, employers and occupations (D-101). A
    // central copy would let one campaign read another's donors.
    //
    // Same suite, same reason (L-18). `contributors` carries no foreign key, so
    // a misfiling of it migrates cleanly and is reported here by name, beside
    // the first test's exact list; `contributions` carries one to
    // `contributors`, so it misfiles only together with it.
    expect(Schema::hasTable('contributors'))->toBeFalse()
        ->and(Schema::hasTable('contributions'))->toBeFalse();
});
