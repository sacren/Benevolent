<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

/**
 * A donor's answer is recorded against a contributor addressed by its id, which
 * restarts at 1 in every campaign (D-123). So the Host header must say which
 * campaign is meant, over HTTP, with an operator signed in for real, as
 * CampaignFollowUpHttpIsolationTest proves for a contribution's id.
 *
 * **What makes it worth a test**: the failure is one campaign's donor given
 * another person's occupation and employer, in a record a committee reports.
 *
 * Provisions its own campaigns, for L-10's reason.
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
 * Put one Owner and one contributor missing an employer into a campaign, named
 * so that the page's props say which campaign answered.
 *
 * Named for what it stocks, because a global function cannot be declared twice.
 */
function stockUnansweredContributor(Tenant $campaign, string $operatorEmail, string $name): Contributor
{
    tenancy()->initialize($campaign);

    User::factory()->owner()->create(['email' => $operatorEmail]);

    $contributor = Contributor::factory()->create(['name' => $name, 'employer' => null]);
    Contribution::factory()->for($contributor)->create(['received_on' => '2026-03-02']);

    tenancy()->end();

    return $contributor;
}

test('a contributor id both campaigns use is answered and recorded against the host\'s campaign only', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $harbor = Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail();
    $ridge = Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail();

    $harborDonor = stockUnansweredContributor($harbor, 'operator@harbor-cleanup.test', 'Harriet Harbor');
    $ridgeDonor = stockUnansweredContributor($ridge, 'operator@ridge-restoration.test', 'Rufus Ridge');

    // The premise: the two ids really collide.
    expect($harborDonor->getKey())->toBe($ridgeDonor->getKey());

    $this->post('http://harbor-cleanup.test/login', [
        'email' => 'operator@harbor-cleanup.test',
        'password' => 'password',
    ])->assertRedirect();

    $response = $this->get('http://harbor-cleanup.test/contributors/'.$harborDonor->getKey().'/answers/create')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('contributors/answers/Create')
            ->where('contributor.name', 'Harriet Harbor')
            ->where('auth.user.email', 'operator@harbor-cleanup.test')
        );

    expect(json_encode($response->inertiaProps()))->not->toContain('Rufus Ridge');

    $this->post('http://harbor-cleanup.test/contributors/'.$harborDonor->getKey().'/answers', [
        'received_on' => '2026-03-10',
        'employer' => 'Harbor Freight Office',
    ])->assertRedirect();

    Auth::forgetGuards();

    tenancy()->initialize($harbor);
    $harborEmployers = ContributorAnswer::query()->pluck('employer')->all();
    tenancy()->end();

    tenancy()->initialize($ridge);
    $ridgeCount = ContributorAnswer::query()->count();
    tenancy()->end();

    expect($harborEmployers)->toBe(['Harbor Freight Office'])
        ->and($ridgeCount)->toBe(0);
});
