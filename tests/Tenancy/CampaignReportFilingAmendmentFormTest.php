<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ReportFiling;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * What the amended report form needs two campaigns or a real session to show
 * (D-156), for the reasons CampaignReportFilingCorrectionFormTest gives: a
 * filing's id restarts at 1 in every campaign, and a refused form is kept in
 * the central `sessions` table, outside every campaign's erasure.
 *
 * Provisions its own campaigns, for L-10's reason.
 */
beforeEach(function (): void {
    Artisan::call('migrate:fresh');

    Artisan::call('campaign:create', ['name' => 'Harbor Cleanup', 'domain' => 'harbor-cleanup.test']);
    Artisan::call('campaign:create', ['name' => 'Ridge Restoration', 'domain' => 'ridge-restoration.test']);

    $this->travelTo('2026-06-15 12:00:00');
});

afterEach(function (): void {
    tenancy()->end();

    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/**
 * Put one Owner, one donor and one filing into a campaign.
 */
function stockFilingToAmend(string $slug, string $donor): ReportFiling
{
    tenancy()->initialize(Tenant::query()->where('slug', $slug)->firstOrFail());

    User::factory()->owner()->create(['email' => "operator@$slug.test"]);
    Contribution::factory()->for(Contributor::factory()->create(['name' => $donor]))->create(['received_on' => '2026-03-02']);
    $filing = ReportFiling::factory()->create(['close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15']);

    tenancy()->end();

    return $filing;
}

test('a filing id both campaigns use is amended in the host\'s campaign only, and one it lacks is not found', function (): void {
    $harbor = stockFilingToAmend('harbor-cleanup', 'Harriet Harbor');
    $ridge = stockFilingToAmend('ridge-restoration', 'Rufus Ridge');
    tenancy()->initialize(Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail());
    $ridgeAlone = ReportFiling::factory()->create(['close_of_books' => '2025-12-31', 'filed_on' => '2026-01-31']);
    tenancy()->end();

    // The premise: the two ids really collide, and the third does not.
    expect($harbor->getKey())->toBe($ridge->getKey())
        ->and($ridgeAlone->getKey())->not->toBe($harbor->getKey());

    $this->post('http://harbor-cleanup.test/login', ['email' => 'operator@harbor-cleanup.test', 'password' => 'password'])->assertRedirect();

    $this->get("http://harbor-cleanup.test/report-filings/{$harbor->getKey()}/amendments/create")->assertOk();
    $this->post("http://harbor-cleanup.test/report-filings/{$harbor->getKey()}/amendments", ['filed_on' => '2026-05-20'])->assertRedirect()->assertSessionHasNoErrors();
    $this->get("http://harbor-cleanup.test/report-filings/{$ridgeAlone->getKey()}/amendments/create")->assertNotFound();
    $this->post("http://harbor-cleanup.test/report-filings/{$ridgeAlone->getKey()}/amendments", ['filed_on' => '2026-05-20'])->assertNotFound();

    Auth::forgetGuards();
    $held = [];
    foreach (['harbor-cleanup', 'ridge-restoration'] as $slug) {
        tenancy()->initialize(Tenant::query()->where('slug', $slug)->firstOrFail());
        $held[$slug] = ReportFiling::query()->orderBy('id')->get()->map(fn (ReportFiling $filing): ?string => $filing->lastAmendedOn())->all();
        tenancy()->end();
    }

    expect($held)->toBe(['harbor-cleanup' => ['2026-05-20'], 'ridge-restoration' => [null, null]]);
});

test('a refused amended report leaves the refused date in the central session and no donor', function (): void {
    // Production keeps sessions in the central database; the suite's own array
    // driver would hide what is written there.
    config(['session.driver' => 'database']);
    $filing = stockFilingToAmend('harbor-cleanup', 'Harriet Quillfeather');
    $this->post('http://harbor-cleanup.test/login', ['email' => 'operator@harbor-cleanup.test', 'password' => 'password'])->assertRedirect();

    // The login's cookie, for CampaignContributionCorrectionTest's reason.
    $this->withCookie((string) config('session.cookie'), app('session.store')->getId())
        ->from("http://harbor-cleanup.test/report-filings/{$filing->getKey()}/amendments/create")
        ->post("http://harbor-cleanup.test/report-filings/{$filing->getKey()}/amendments", ['filed_on' => '2031-07-19'])
        ->assertInvalid(['filed_on']);

    tenancy()->end();
    $payloads = DB::table('sessions')->pluck('payload')->map(fn (string $payload): string => (string) base64_decode($payload))->implode("\n");

    // The refused date is there, so the search reads what was written.
    expect($payloads)->toContain('2031-07-19')
        ->not->toContain('Quillfeather');
});
