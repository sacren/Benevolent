<?php

declare(strict_types=1);

use App\Models\Blast;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\Supporter;
use App\Models\User;
use Tests\Concerns\RunsInCampaignContext;
use Tests\Support\LoopbackHost;

/*
 * The dashboard, opened in a real browser by each role (D-132).
 *
 * **Justified by a defect a server-side assertion cannot see:** the part about
 * contributions is absent from a Staff operator's data, and a page that read
 * it without asking would throw, render nothing, and still answer 200 with the
 * right component name. Which numbers are sent, and to whom, is covered by
 * tests/Campaign/DashboardTest.php.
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

test('the page opens for an owner with the follow-ups, and for staff without them', function (): void {
    Supporter::factory()->count(3)->create();
    Blast::factory()->queued()->create(['subject' => 'Town hall on Thursday']);
    Blast::factory()->failed()->create(['subject' => 'Volunteer thanks']);
    Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null]))
        ->create(['amount_cents' => 25000, 'received_on' => now()->subDays(5)->toDateString()]);

    $this->actingAs(User::factory()->owner()->create());

    visit('/dashboard')
        ->assertSee('1 follow-up request is due')
        ->assertPresent('[data-test="missed-follow-ups"]')
        ->assertSee('Town hall on Thursday')
        ->assertSeeIn('[data-test="stopped"]', 'Volunteer thanks')
        ->assertSeeIn('[data-test="supporters-mailable"]', '3')
        // The sidebar, so the page is inside the campaign's layout.
        ->assertSee('Segments')
        ->assertDontSee('Documentation')
        ->assertNoJavaScriptErrors();

    $this->actingAs(User::factory()->create());

    visit('/dashboard')
        ->assertSee('Town hall on Thursday')
        ->assertSeeIn('[data-test="supporters-mailable"]', '3')
        ->assertSee('Segments')
        ->assertMissing('[data-test="missed-follow-ups"]')
        ->assertDontSee('follow-up')
        ->assertNoJavaScriptErrors();
});

test('an empty campaign is told what to do first', function (): void {
    $this->actingAs(User::factory()->create());

    visit('/dashboard')
        ->assertSee('Nothing is waiting.')
        ->assertSee('Upload a list')
        ->assertSee('Add a supporter')
        ->assertMissing('[data-test="stopped"]')
        ->assertNoJavaScriptErrors();
});
