<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\ReportFiling;
use App\Models\User;
use Tests\Concerns\RunsInCampaignContext;
use Tests\Support\LoopbackHost;

/*
 * An amended report recorded in a real browser by a signed-in Owner (D-156).
 *
 * **Justified by what a server-side assertion cannot see**: that the form says
 * before saving what an amended report does and that its day cannot be changed
 * (D-162), quotes the two sentences about other reports (D-163), and that the
 * amended day reaches the sentences the two pages build from the data, none of
 * them saying that anything was repaired (D-160). What is stored, who may
 * record one and what each rule then reads are the campaign suite's.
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

test('the form opens from the filings page, and both pages then show the day the report was filed again', function (): void {
    // Received, closed and filed on one day and answered the next, because
    // information that arrives after an election day is never called late.
    $day = fn (int $daysAgo): string => now()->subDays($daysAgo)->toDateString();
    $filing = ReportFiling::factory()->create(['report_type' => ReportType::JulyQuarterly, 'close_of_books' => $day(30), 'filed_on' => $day(30)]);
    $donor = Contributor::factory()->create(['employer' => null, 'occupation' => 'Nurse']);
    $contribution = Contribution::factory()->for($donor)->create(['amount_cents' => 25000, 'received_on' => $day(30)]);
    ContributorAnswer::factory()->for($donor)->create(['received_on' => $day(29), 'occupation' => null, 'employer' => 'Riverside Hospital']);
    $contribution->correct(26000, $day(30));
    [$id, $gift, $amended] = [$filing->getKey(), $contribution->getKey(), $day(10)];
    $again = "The July quarterly report filed {$day(30)} was filed again on $amended to amend it";

    $this->actingAs(User::factory()->owner()->create());

    // Corrected today, so an amended report of ten days ago is not since then.
    visit('/contributions')
        ->assertMissing("[data-test=\"contributor-amended-$gift\"]")
        ->assertDontSeeIn("[data-test=\"filed-before-answer-$gift\"]", 'filed again')
        ->assertSeeIn("[data-test=\"contributor-amendment-unread-$gift\"]", 'An amended report recorded here is counted, and none filed on or after the day of the correction is recorded.')
        ->assertNoJavaScriptErrors();

    visit('/report-filings')
        ->assertMissing("[data-test=\"filing-amendments-$id\"]")
        ->click("[data-test=\"amend-filing-$id\"]")
        ->assertSee('can lengthen how long contributors\' records are kept')
        ->assertSee('No FEC rule was found that says whether it must')
        ->assertSee('cannot be changed or removed')
        ->assertSee('the committee must also amend any subsequent reports affected by the change')
        ->assertSee('Amendments must be filed for all reports that cover the two-year election cycle')
        ->fill('#filed_on', $amended)
        ->click('[data-test="record-amendment"]')
        ->assertSee('Contributors whose last day of keeping moved: 1.')
        ->assertSeeIn("[data-test=\"filing-amendments-$id\"]", "Filed again $amended to amend it")
        ->assertNoJavaScriptErrors();

    visit('/contributions')
        ->assertSeeIn("[data-test=\"contributor-amended-$gift\"]", "$again, which is what sets that day.")
        ->assertSeeIn("[data-test=\"filed-before-answer-$gift\"]", "$again. What was amended is not recorded here.")
        ->assertDontSeeIn("[data-test=\"filed-before-correction-$gift\"]", 'filed again')
        ->assertNoJavaScriptErrors();

    $filing->amend(now()->utc()->toDateString());
    $today = now()->utc()->toDateString();

    visit('/contributions')
        ->assertSeeIn("[data-test=\"filed-before-correction-$gift\"]", "The July quarterly report filed {$day(30)} was filed again on $today to amend it. What was amended is not recorded here.")
        ->assertSeeIn("[data-test=\"contributor-amendment-unread-$gift\"]", "An amended report recorded here is counted. Filed on or after the day of the correction: $today.")
        ->assertNoJavaScriptErrors();
});
