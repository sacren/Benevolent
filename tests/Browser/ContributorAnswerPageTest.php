<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\User;
use Tests\Concerns\RunsInCampaignContext;
use Tests\Support\LoopbackHost;

/*
 * The answer form, opened in a real browser by a signed-in Owner (D-121).
 *
 * **Justified by what a server-side assertion cannot see: which fields exist is
 * decided in the browser.** A field the contributor already gave is not
 * offered (D-126), and ticking the refusal takes the others away (D-124), so a
 * page that kept them would send a refusal the server must refuse. Its
 * breadcrumb also reads a prop, as FollowUpPageTest says of its own.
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

test('only the missing field is offered, a refusal takes it away, and the list then shows the refusal and the answer', function (): void {
    $donor = Contributor::factory()->create(['name' => 'Quinn Follow', 'occupation' => 'Teacher', 'employer' => null]);
    $contribution = Contribution::factory()->for($donor)
        ->create(['amount_cents' => 25000, 'received_on' => now()->subDays(9)->toDateString()]);

    $this->actingAs(User::factory()->owner()->create());

    $page = visit('/contributors/'.$donor->getKey().'/answers/create');

    // Each absence is paired with a presence: the employer's selector matches
    // before and after the refusal, and the occupation's id exists on the
    // contribution form.
    $page->assertSee('Quinn Follow')
        ->assertMissing('#occupation')
        ->assertPresent('#employer')
        ->click('#declined')
        ->assertMissing('#employer')
        ->fill('#received_on', now()->subDays(5)->toDateString())
        ->click('[data-test="record-answer"]')
        ->assertSee('Answer recorded.')
        ->assertSee('declined')
        ->assertSeeIn('[data-test="contribution-follow-up-'.$contribution->getKey().'"]', 'Due')
        ->assertNoJavaScriptErrors();

    $page->click('[data-test="record-answer-'.$contribution->getKey().'"]')
        ->fill('#received_on', now()->subDays(2)->toDateString())
        ->fill('#employer', 'Riverside School')
        ->click('[data-test="record-answer"]')
        ->assertSee('Answer recorded.')
        ->assertSee('Riverside School')
        ->assertSeeIn('[data-test="contribution-follow-up-'.$contribution->getKey().'"]', 'Answered')
        ->assertNoJavaScriptErrors();

    expect(ContributorAnswer::query()->orderBy('id')->pluck('declined')->all())->toBe([true, false]);
});
