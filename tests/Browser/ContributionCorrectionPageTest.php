<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ReportFiling;
use App\Models\User;
use Tests\Concerns\RunsInCampaignContext;
use Tests\Support\LoopbackHost;

/*
 * A contribution corrected in a real browser by a signed-in Owner (D-138).
 *
 * **Justified by what a server-side assertion cannot see**: the form's amount
 * is turned from cents into dollars in the browser, and what was first typed,
 * the follow-up it had and the report that covers it are sentences the page
 * builds from the data. What is stored, who may correct and what each rule
 * then reads are covered by the campaign suite.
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

test('the form opens from the list holding what stands, and the list then shows the right amount and the first one', function (): void {
    $receivedOn = now()->subDays(20)->toDateString();
    ReportFiling::factory()->create(['close_of_books' => now()->subDays(10)->toDateString(), 'filed_on' => now()->subDays(2)->toDateString()]);
    $contribution = Contribution::factory()
        ->for(Contributor::factory()->create(['name' => 'Quinn Mistyped', 'employer' => null]))
        ->create(['amount_cents' => 2550, 'received_on' => $receivedOn]);
    $id = $contribution->getKey();

    $this->actingAs(User::factory()->owner()->create());

    $page = visit('/contributions');

    $page->assertMissing("[data-test=\"contribution-corrections-$id\"]")
        ->assertMissing("[data-test=\"filed-before-correction-$id\"]")
        ->click("[data-test=\"correct-contribution-$id\"]")
        ->assertSee('Quinn Mistyped')
        ->assertValue('#amount', '25.50')
        ->assertValue('#received_on', $receivedOn)
        ->fill('#amount', '255.00')
        ->click('[data-test="correct-contribution"]')
        ->assertSee('Contribution corrected.')
        ->assertSee('$255.00')
        ->assertSeeIn("[data-test=\"contribution-corrections-$id\"]", "First typed: \$25.50, received $receivedOn")
        ->assertSeeIn("[data-test=\"first-typed-follow-up-$id\"]", 'Not owed')
        ->assertSeeIn("[data-test=\"filed-before-correction-$id\"]", 'April quarterly')
        ->assertNoJavaScriptErrors();
});
