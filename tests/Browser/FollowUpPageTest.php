<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\FollowUpRequest;
use App\Models\User;
use Tests\Concerns\RunsInCampaignContext;
use Tests\Support\LoopbackHost;

/*
 * The follow-up form, opened in a real browser by a signed-in Owner (D-113).
 *
 * **Justified by two defect classes a server-side assertion cannot see:**
 *
 *   1. **The form's layout reads its own props.** Its breadcrumb names the
 *      contribution's id, so a static defineOptions() would throw, Vue would
 *      render nothing, and the route would still answer 200 with the right
 *      component name.
 *
 *   2. **Which fields exist depends on the method chosen, in the browser.** The
 *      envelope box belongs to a mailed request only, and the memorandum is
 *      required for a telephone one only. The server refuses a missing memo
 *      either way, but only the page decides whether an owner is shown the
 *      envelope at all, and an unticked box sends nothing, so a form that
 *      never showed it would record every mailed request as sent without one.
 *
 * What is stored, who may record, and which dates are refused are covered by
 * the campaign suite.
 */

uses(RunsInCampaignContext::class);

beforeEach(function (): void {
    $this->enterCampaignContext();

    LoopbackHost::claimFor($this->campaign);
});

afterEach(function (): void {
    LoopbackHost::release();

    $this->leaveCampaignContext();
});

test('the envelope box appears for a mailed request only, and the memorandum is required for a telephone one only', function (): void {
    $contribution = Contribution::factory()
        ->for(Contributor::factory()->create(['name' => 'Quinn Follow', 'employer' => null]))
        ->create(['amount_cents' => 25000, 'received_on' => now()->subDays(5)->toDateString()]);

    $this->actingAs(User::factory()->owner()->create());

    $page = visit('/contributions/'.$contribution->getKey().'/follow-ups/create');

    // Defect class 1: the contributor's name is a prop, so seeing it proves Vue
    // mounted with the props the layout callback was handed.
    $page->assertSee('Quinn Follow')
        ->assertNoJavaScriptErrors();

    // Defect class 2. Each absence is paired with the same selector present
    // under another method, so the selector is shown able to match.
    $page->select('#method', 'email')
        ->assertMissing('#envelope_enclosed')
        ->assertScript("document.querySelector('#memo').required", false);

    $page->select('#method', 'mail')
        ->assertPresent('#envelope_enclosed')
        ->assertScript("document.querySelector('#memo').required", false);

    $page->select('#method', 'telephone')
        ->assertMissing('#envelope_enclosed')
        ->assertScript("document.querySelector('#memo').required", true)
        ->assertNoJavaScriptErrors();
});

test('a mailed request with the box ticked is recorded with its envelope, and the list shows it met', function (): void {
    $contribution = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null]))
        ->create(['amount_cents' => 25000, 'received_on' => now()->subDays(5)->toDateString()]);

    $this->actingAs(User::factory()->owner()->create());

    $page = visit('/contributions/'.$contribution->getKey().'/follow-ups/create');

    $page->fill('#requested_on', now()->subDays(2)->toDateString())
        ->select('#method', 'mail')
        ->click('#envelope_enclosed')
        ->click('[data-test="record-follow-up"]')
        ->assertSee('Follow-up request recorded.')
        ->assertSeeIn('[data-test="contribution-follow-up-'.$contribution->getKey().'"]', 'Met')
        ->assertNoJavaScriptErrors();

    expect(FollowUpRequest::query()->sole()->envelope_enclosed)->toBeTrue();
});
