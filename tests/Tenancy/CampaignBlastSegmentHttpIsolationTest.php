<?php

declare(strict_types=1);

use App\Models\Blast;
use App\Models\Segment;
use App\Models\Supporter;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;

/**
 * The path Step 4 created: a blast in one campaign pointing at a segment, over
 * HTTP, with two campaigns whose segments share an id.
 *
 * **This is a cross-*module* claim and no existing file makes it.**
 * CampaignSegmentHttpIsolationTest proves a segment id resolves against the
 * Host header on the segment pages and on the supporter list. CampaignBlastHttp-
 * IsolationTest proves a blast id does the same on the blast pages. Neither
 * touches the join between them, and until Step 4 there was no join to touch --
 * so this is exactly the shape Phase 2's exit found unmet, where adjacent
 * proofs summed to something that looked like the missing one.
 *
 * **What is new, and what makes it worth a file rather than a case.** A blast's
 * aim is now a foreign key rather than a value on its own row, so answering
 * "who would this blast reach" means following a pointer to a second table
 * before any supporter is selected. Segment ids restart at 1 in every campaign
 * (L-27), so the number in `blasts.segment_id` says nothing about which
 * campaign's rule is meant; the answer has to come from the connection tenancy
 * opened, and it has to come out right in a *worker's* reading of it as much as
 * a page's.
 *
 * **The failure this guards against is not a 404.** It is a message going to
 * the wrong people -- one campaign's blast narrowed by another campaign's
 * postcodes -- and there is no unsending. That is why the assertions below are
 * on *who* and *how many*, never on a status code.
 *
 * **actingAs() would answer the identity question wrongly**, binding a User
 * straight into the guard so nobody is ever looked up. These tests sign in for
 * real, through the login route, on the campaign's own hostname.
 *
 * Provisions its own campaigns rather than using the campaign harness, for
 * L-10's reason: that trait holds one campaign per file inside a transaction
 * that switching to a second campaign would purge.
 */
beforeEach(function (): void {
    Artisan::call('migrate:fresh');

    Artisan::call('campaign:create', ['name' => 'Harbor Cleanup', 'domain' => 'harbor-cleanup.test']);
    Artisan::call('campaign:create', ['name' => 'Ridge Restoration', 'domain' => 'ridge-restoration.test']);
});

afterEach(function (): void {
    tenancy()->end();

    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/**
 * Put one Owner, one segment and an uneven supporter list into a campaign.
 *
 * **The two campaigns get the same segment name and different rules, and
 * deliberately different-sized audiences.** The shared name means the name
 * cannot say which campaign answered; the shared id means the URL cannot
 * either. What is left is the rule and the people it selects -- and the sizes
 * are made unequal on purpose, because two campaigns whose aims happen to reach
 * the same number of people would let a leak pass as a match.
 *
 * Named for the pair it stocks rather than `stock()` or `stockSegments()`:
 * tests/Pest.php records that a global function cannot be declared twice and
 * both of those names are taken by the two files this one sits between. A
 * second declaration is a fatal redeclare rather than a failing test.
 *
 * @param  list<string>  $postcodes  one supporter per entry, subscribed
 * @return array{0: User, 1: Segment}
 */
function stockBlastSegments(Tenant $campaign, string $operatorEmail, string $prefix, array $postcodes): array
{
    tenancy()->initialize($campaign);

    $operator = User::factory()->owner()->create(['email' => $operatorEmail]);

    foreach ($postcodes as $index => $postcode) {
        Supporter::factory()->create([
            'email' => 'supporter'.$index.'@'.$campaign->slug.'.test',
            'postcode' => $postcode,
        ]);
    }

    $segment = Segment::factory()
        ->narrowedToPostcodes([$prefix])
        ->create(['name' => 'Dockside streets']);

    tenancy()->end();

    return [$operator, $segment];
}

/**
 * Put one Owner, one *district* segment and a supporter list into a campaign.
 *
 * The district twin of stockBlastSegments(), and the two campaigns get
 * different seats over the same supporter ZIP codes on purpose: both hold
 * somebody in MA-07 and somebody in CA-37, so a leak cannot hide behind a
 * campaign that had nobody the other campaign's rule could have reached.
 *
 * **Named `stockBlastDistrictSegments` rather than the obvious
 * `stockDistrictSegments`, which CampaignSegmentHttpIsolationTest already
 * declares.** A global function cannot be declared twice in one process, and
 * the collision is a PHP fatal at load rather than a failing test -- invisible
 * to a run of this file alone, which is how it was found here: green on its
 * own, fatal in the suite.
 *
 * @param  list<string>  $postcodes  one supporter per entry, subscribed
 * @return array{0: User, 1: Segment}
 */
function stockBlastDistrictSegments(Tenant $campaign, string $operatorEmail, string $seat, array $postcodes): array
{
    tenancy()->initialize($campaign);

    $operator = User::factory()->owner()->create(['email' => $operatorEmail]);

    foreach ($postcodes as $index => $postcode) {
        Supporter::factory()->create([
            'email' => 'supporter'.$index.'@'.$campaign->slug.'.test',
            'postcode' => $postcode,
        ]);
    }

    $segment = Segment::factory()
        ->inDistrict($seat)
        ->create(['name' => 'Home district list']);

    tenancy()->end();

    return [$operator, $segment];
}

/**
 * Sign an operator in for real, on their campaign's own hostname.
 */
function signInAt(string $host, string $email): void
{
    Auth::forgetGuards();

    test()->post('http://'.$host.'/login', [
        'email' => $email,
        'password' => 'password',
    ])->assertRedirect();
}

test('the compose form offers the host campaign\'s segments and never another campaign\'s', function (): void {
    $harbor = Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail();
    $ridge = Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail();

    [, $harborSegment] = stockBlastSegments($harbor, 'operator@harbor-cleanup.test', '902', ['90210', '90211', '02139']);
    [, $ridgeSegment] = stockBlastSegments($ridge, 'operator@ridge-restoration.test', '021', ['90210', '02139', '02138', '02141']);

    // The premise the rest of the file rests on, asserted rather than assumed.
    // Were the ids ever to stop colliding, every test below would keep passing
    // while testing nothing.
    expect($harborSegment->getKey())->toBe($ridgeSegment->getKey())
        ->and($harborSegment->name)->toBe($ridgeSegment->name);

    signInAt('harbor-cleanup.test', 'operator@harbor-cleanup.test');

    // The positive half, in the same run and through the same session: without
    // it the negative is satisfied by a page that offers nobody anything.
    $response = $this->get('http://harbor-cleanup.test/blasts/create')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('blasts/Create')
            ->has('segments', 1)
            ->where('segments.0.postcode_prefixes', ['902'])
            ->where('auth.user.email', 'operator@harbor-cleanup.test')
        );

    // Asserted on the rule rather than the name, because the name is
    // identical in both campaigns and would prove nothing. Searched in the
    // page's props rather than its HTML: the HTML also carries the build's
    // asset hashes, and a hash can hold any three digits.
    expect(json_encode($response->inertiaProps()))->not->toContain('021');

    signInAt('ridge-restoration.test', 'operator@ridge-restoration.test');

    $response = $this->get('http://ridge-restoration.test/blasts/create')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('segments', 1)
            ->where('segments.0.postcode_prefixes', ['021'])
            ->where('auth.user.email', 'operator@ridge-restoration.test')
        );

    expect(json_encode($response->inertiaProps()))->not->toContain('902');
});

test('a blast aimed by an id both campaigns use reaches the host campaign\'s own people', function (): void {
    // **The claim this file exists to make.** The id in the form is the same
    // number on both hosts and means a different rule in each, so a blast
    // aimed with it reaches a different set of people depending on which
    // campaign answered -- and the sets are different sizes on purpose, so a
    // leak shows as a wrong number rather than as a coincidence.
    $harbor = Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail();
    $ridge = Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail();

    [, $harborSegment] = stockBlastSegments($harbor, 'operator@harbor-cleanup.test', '902', ['90210', '90211', '02139']);
    [, $ridgeSegment] = stockBlastSegments($ridge, 'operator@ridge-restoration.test', '021', ['90210', '02139', '02138', '02141']);

    expect($harborSegment->getKey())->toBe($ridgeSegment->getKey());

    signInAt('harbor-cleanup.test', 'operator@harbor-cleanup.test');

    $this->post('http://harbor-cleanup.test/blasts', [
        'subject' => 'Dockside works begin',
        'body' => 'The consultation closes on Friday.',
        'segment_id' => (string) $harborSegment->getKey(),
    ])->assertRedirect();

    tenancy()->initialize($harbor);
    $harborBlast = Blast::query()->sole();
    tenancy()->end();

    // Two supporters in 902, not the three this campaign holds and not the
    // three the *other* campaign's rule would have selected from its own list.
    $this->get('http://harbor-cleanup.test/blasts/'.$harborBlast->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('blast.segment_id', $harborSegment->getKey())
            ->where('audienceSize', 2)
        );

    signInAt('ridge-restoration.test', 'operator@ridge-restoration.test');

    $this->post('http://ridge-restoration.test/blasts', [
        'subject' => 'Ridge path closure',
        'body' => 'The path is shut for six weeks.',
        // The same number, submitted on the other host.
        'segment_id' => (string) $ridgeSegment->getKey(),
    ])->assertRedirect();

    tenancy()->initialize($ridge);
    $ridgeBlast = Blast::query()->sole();
    tenancy()->end();

    $this->get('http://ridge-restoration.test/blasts/'.$ridgeBlast->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('auth.user.email', 'operator@ridge-restoration.test')
            // Three in 021. Different from the two above, so this cannot be
            // satisfied by an audience that resolved the wrong campaign's rule.
            ->where('audienceSize', 3)
        );
});

test('the blast list names the host campaign\'s own narrowing, never the other\'s', function (): void {
    $harbor = Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail();
    $ridge = Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail();

    [, $harborSegment] = stockBlastSegments($harbor, 'operator@harbor-cleanup.test', '902', ['90210', '90211', '02139']);
    [, $ridgeSegment] = stockBlastSegments($ridge, 'operator@ridge-restoration.test', '021', ['90210', '02139', '02138', '02141']);

    expect($harborSegment->getKey())->toBe($ridgeSegment->getKey());

    tenancy()->initialize($harbor);
    Blast::factory()->aimedAtSegment($harborSegment)->create(['subject' => 'Dockside works begin']);
    tenancy()->end();

    tenancy()->initialize($ridge);
    Blast::factory()->aimedAtSegment($ridgeSegment)->create(['subject' => 'Ridge path closure']);
    tenancy()->end();

    signInAt('harbor-cleanup.test', 'operator@harbor-cleanup.test');

    // The eager load follows the pointer into a second table, which is the
    // step this page did not take before Step 4 -- and the one place a
    // relation resolved against the wrong connection would show as a name.
    $response = $this->get('http://harbor-cleanup.test/blasts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('blasts', 1)
            ->where('blasts.0.segment.postcode_prefixes', ['902'])
        )
        ->assertDontSee('Ridge path closure');

    expect(json_encode($response->inertiaProps()))->not->toContain('021');

    signInAt('ridge-restoration.test', 'operator@ridge-restoration.test');

    $response = $this->get('http://ridge-restoration.test/blasts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('blasts', 1)
            ->where('blasts.0.segment.postcode_prefixes', ['021'])
        )
        ->assertDontSee('Dockside works begin');

    expect(json_encode($response->inertiaProps()))->not->toContain('902');
});

test('a segment one campaign has a blast aimed at is still removable in the other', function (): void {
    // **The deletion refusal is per campaign, and nothing else in the suite
    // says so.** Both campaigns hold segment 1; only Harbor has a blast aimed
    // at it. A refusal computed against the wrong connection would either
    // block Ridge from removing a segment nothing points at, or let Harbor
    // remove one that a blast names -- and the second is the direction that
    // loses a record of what a campaign said.
    $harbor = Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail();
    $ridge = Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail();

    [, $harborSegment] = stockBlastSegments($harbor, 'operator@harbor-cleanup.test', '902', ['90210', '90211', '02139']);
    [, $ridgeSegment] = stockBlastSegments($ridge, 'operator@ridge-restoration.test', '021', ['90210', '02139', '02138', '02141']);

    expect($harborSegment->getKey())->toBe($ridgeSegment->getKey());

    tenancy()->initialize($harbor);
    Blast::factory()->aimedAtSegment($harborSegment)->create();
    tenancy()->end();

    signInAt('ridge-restoration.test', 'operator@ridge-restoration.test');

    // Ridge removes its own segment, which nothing in Ridge points at.
    $this->delete('http://ridge-restoration.test/segments/'.$ridgeSegment->getKey())
        ->assertRedirect();

    tenancy()->initialize($ridge);
    expect(Segment::query()->count())->toBe(0);
    tenancy()->end();

    signInAt('harbor-cleanup.test', 'operator@harbor-cleanup.test');

    // Harbor cannot remove its own, because Harbor's blast is aimed at it --
    // and the fact that the identically-numbered segment next door has just
    // been deleted makes no difference to that.
    $this->delete('http://harbor-cleanup.test/segments/'.$harborSegment->getKey())
        ->assertRedirect();

    tenancy()->initialize($harbor);
    expect(Segment::query()->count())->toBe(1)
        ->and(Blast::query()->sole()->segment_id)->toBe($harborSegment->getKey());
    tenancy()->end();
});

test('committing a blast freezes the host campaign\'s rule, never the other campaign\'s', function (): void {
    // **D-27(a) asked across the boundary this file exists to guard.** The
    // freeze happens inside the statement that commits the blast, and that
    // statement reads the segment through a pointer whose id means a different
    // rule in each campaign. A freeze computed against the wrong connection
    // would write another campaign's postcodes onto this campaign's blast --
    // and because the frozen rule is now what the send walks, that is not a
    // wrong label on a page but the wrong people receiving a message.
    //
    // Queue::fake() because the subject here is the row the request wrote, not
    // the send. What a worker does with it is CampaignBlastSendingTest's.
    Queue::fake();

    $harbor = Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail();
    $ridge = Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail();

    [, $harborSegment] = stockBlastSegments($harbor, 'operator@harbor-cleanup.test', '902', ['90210', '90211', '02139']);
    [, $ridgeSegment] = stockBlastSegments($ridge, 'operator@ridge-restoration.test', '021', ['90210', '02139', '02138', '02141']);

    // The premise, asserted rather than assumed: were the ids to stop
    // colliding this would keep passing while testing nothing.
    expect($harborSegment->getKey())->toBe($ridgeSegment->getKey());

    foreach ([
        ['harbor-cleanup', $harbor, $harborSegment, '902'],
        ['ridge-restoration', $ridge, $ridgeSegment, '021'],
    ] as [$slug, $campaign, $segment, $ownPrefix]) {
        signInAt($slug.'.test', 'operator@'.$slug.'.test');

        $this->post('http://'.$slug.'.test/blasts', [
            'subject' => 'Aimed at '.$ownPrefix,
            'body' => 'The consultation closes on Friday.',
            'segment_id' => (string) $segment->getKey(),
        ])->assertRedirect();

        tenancy()->initialize($campaign);
        $blast = Blast::query()->sole();
        tenancy()->end();

        // Still a draft, so nothing is frozen yet -- which is what makes the
        // assertion after the send a change rather than a restatement.
        expect($blast->committed_prefixes)->toBeNull();

        $this->post('http://'.$slug.'.test/blasts/'.$blast->getKey().'/send')
            ->assertRedirect();

        tenancy()->initialize($campaign);
        $committed = Blast::query()->sole();
        tenancy()->end();

        expect($committed->committed_prefixes)->toBe([$ownPrefix])
            ->and($committed->segment_id)->toBe($segment->getKey());
    }

    // Both campaigns, read back together, because the failure this guards is
    // one campaign's rule appearing on the other's blast and a per-campaign
    // assertion in a loop can pass twice against a value captured once.
    tenancy()->initialize($harbor);
    expect(Blast::query()->sole()->committed_prefixes)->toBe(['902']);
    tenancy()->end();

    tenancy()->initialize($ridge);
    expect(Blast::query()->sole()->committed_prefixes)->toBe(['021']);
    tenancy()->end();
});

test('editing one campaign\'s segment leaves the other campaign\'s frozen blast alone', function (): void {
    // The other direction, and it is a real mistake rather than the same one
    // written backwards: a frozen rule is only worth having if it stays put,
    // and "stays put" across two campaigns sharing a segment id is a claim
    // about which connection an update reached.
    Queue::fake();

    $harbor = Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail();
    $ridge = Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail();

    [, $harborSegment] = stockBlastSegments($harbor, 'operator@harbor-cleanup.test', '902', ['90210', '90211', '02139']);
    [, $ridgeSegment] = stockBlastSegments($ridge, 'operator@ridge-restoration.test', '021', ['90210', '02139', '02138', '02141']);

    expect($harborSegment->getKey())->toBe($ridgeSegment->getKey());

    tenancy()->initialize($harbor);
    $harborBlast = Blast::factory()->aimedAtSegment($harborSegment)->sent()->create();
    tenancy()->end();

    tenancy()->initialize($ridge);
    $ridgeBlast = Blast::factory()->aimedAtSegment($ridgeSegment)->sent()->create();
    tenancy()->end();

    // Harbor re-aims its own narrowing, over HTTP, on its own host.
    signInAt('harbor-cleanup.test', 'operator@harbor-cleanup.test');

    $this->patch('http://harbor-cleanup.test/segments/'.$harborSegment->getKey(), [
        'name' => 'Dockside streets',
        'postcode_prefixes' => '6060',
    ])->assertRedirect();

    tenancy()->initialize($harbor);
    expect(Segment::query()->sole()->postcode_prefixes)->toBe(['6060'])
        // Harbor's sent blast still says what it went out against.
        ->and($harborBlast->fresh()->committed_prefixes)->toBe(['902']);
    tenancy()->end();

    tenancy()->initialize($ridge);
    expect(Segment::query()->sole()->postcode_prefixes)->toBe(['021'])
        ->and($ridgeBlast->fresh()->committed_prefixes)->toBe(['021']);
    tenancy()->end();
});

test('a district segment id both campaigns use freezes each campaign\'s own seat', function (): void {
    // **Phase 4 exit criterion 4, asked of the aim this step opened.** The
    // prefix half of this claim is two screens up; a district segment reaches
    // people through a *mapping* rather than through a stored list, so the
    // question is asked again of a rule that is read from a relation at commit
    // time. A freeze computed against the wrong connection would write the
    // other campaign's seat onto this campaign's blast, and the frozen list is
    // what the send walks -- so that is not a wrong label but the wrong people
    // receiving a message.
    //
    // Queue::fake() because the subject is the row each request wrote. What a
    // worker does with it is CampaignBlastSendingTest's.
    Queue::fake();

    $harbor = Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail();
    $ridge = Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail();

    // Both campaigns hold the same two ZIP codes: one claimed for MA-07, one
    // claimed for CA-37. Only the seat differs, so nothing but the connection
    // can decide which supporter each campaign's blast reaches.
    [, $harborSegment] = stockBlastDistrictSegments($harbor, 'operator@harbor-cleanup.test', 'MA-07', ['02141', '90232']);
    [, $ridgeSegment] = stockBlastDistrictSegments($ridge, 'operator@ridge-restoration.test', 'CA-37', ['02141', '90232']);

    // The premise, asserted rather than assumed: were the ids to stop
    // colliding this would keep passing while testing nothing.
    expect($harborSegment->getKey())->toBe($ridgeSegment->getKey());

    foreach ([
        ['harbor-cleanup', $harbor, $harborSegment],
        ['ridge-restoration', $ridge, $ridgeSegment],
    ] as [$slug, $campaign, $segment]) {
        signInAt($slug.'.test', 'operator@'.$slug.'.test');

        $this->post('http://'.$slug.'.test/blasts', [
            'subject' => 'Aimed at our own district',
            'body' => 'The consultation closes on Friday.',
            'segment_id' => (string) $segment->getKey(),
        ])->assertRedirect();

        tenancy()->initialize($campaign);
        $blast = Blast::query()->sole();
        tenancy()->end();

        // Still a draft, so nothing is frozen yet -- which makes the assertions
        // below a change rather than a restatement.
        expect($blast->committed_zip_codes)->toBeNull();

        $this->post('http://'.$slug.'.test/blasts/'.$blast->getKey().'/send')
            ->assertRedirect();
    }

    // Both campaigns read back together, because the failure this guards is one
    // campaign's seat appearing on the other's blast, and a per-campaign
    // assertion inside the loop can pass twice against a value captured once.
    tenancy()->initialize($harbor);
    $harborFrozen = Blast::query()->sole()->committed_zip_codes;
    tenancy()->end();

    tenancy()->initialize($ridge);
    $ridgeFrozen = Blast::query()->sole()->committed_zip_codes;
    tenancy()->end();

    // Each campaign froze the ZIP codes of its own seat, named at both ends:
    // the one it must hold and the one belonging to the other campaign's seat,
    // which it must not.
    expect($harborFrozen)->toContain('02141')
        ->and($harborFrozen)->not->toContain('90232')
        ->and($ridgeFrozen)->toContain('90232')
        ->and($ridgeFrozen)->not->toContain('02141')
        // The two seats claim different numbers of ZIP codes, measured off the
        // relation at Step 3, so a list served to both campaigns would also be
        // the wrong length for one of them.
        ->and($harborFrozen)->toHaveCount(17)
        ->and($ridgeFrozen)->toHaveCount(10);
});
