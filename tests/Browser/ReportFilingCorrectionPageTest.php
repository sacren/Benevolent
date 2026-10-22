<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ReportFiling;
use App\Models\User;
use Tests\Concerns\RunsInCampaignContext;
use Tests\Support\LoopbackHost;

/*
 * A report filing corrected in a real browser by a signed-in Owner (D-149).
 *
 * **Justified by what a server-side assertion cannot see**: that the form
 * opens on the values that stand, says before saving that a correction never
 * shortens how long records are kept, and that the earlier values are
 * sentences the two pages build from the data (D-152, D-153). What is stored,
 * who may correct and what each rule then reads are the campaign suite's.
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

test('the form opens from the filings page holding what stands, and both pages then show the first value', function (): void {
    [$closed, $wrong, $right, $today] = [now()->subDays(60)->toDateString(), now()->subDays(10)->toDateString(), now()->subDays(40)->toDateString(), now()->utc()->toDateString()];
    $filing = ReportFiling::factory()->create(['report_type' => ReportType::JulyQuarterly, 'close_of_books' => $closed, 'filed_on' => $wrong]);
    $contribution = Contribution::factory()->for(Contributor::factory()->create())->create(['received_on' => now()->subDays(70)->toDateString()]);
    $id = $filing->getKey();

    $this->actingAs(User::factory()->owner()->create());

    $page = visit('/report-filings');

    $page->assertMissing("[data-test=\"filing-corrections-$id\"]")
        ->click("[data-test=\"correct-filing-$id\"]")
        ->assertSee('never shortens it')
        ->assertSee('A report filed again to amend it is not entered here, but as an amended report')
        ->assertValue('#report_type', 'july_quarterly')
        ->assertValue('#close_of_books', $closed)
        ->assertValue('#filed_on', $wrong)
        ->fill('#filed_on', $right)
        ->click('[data-test="correct-filing"]')
        ->assertSee('Contributors whose last day of keeping moved: 0.')
        ->assertSeeIn("[data-test=\"filing-corrections-$id\"]", "First typed: July quarterly, closing $closed, filed $wrong, corrected $today")
        ->assertNoJavaScriptErrors();

    visit('/contributions')
        ->assertSeeIn("[data-test=\"contributor-earlier-filing-{$contribution->getKey()}\"]", "recorded as closing $closed and filed $wrong until it was corrected $today")
        ->assertNoJavaScriptErrors();
});
