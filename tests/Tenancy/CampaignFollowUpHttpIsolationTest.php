<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\FollowUpRequest;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

/**
 * A follow-up request is recorded against a contribution addressed by its id,
 * the first donations route to take one (D-113). Contribution ids restart at 1
 * in every campaign, so nothing in `contributions/1/follow-ups` says which
 * campaign is meant: the Host header must, over HTTP, with an operator signed
 * in for real, as CampaignSegmentHttpIsolationTest proves for segments.
 *
 * **What makes it worth a test**: the failure is not a 404 anybody notices. It
 * is a memorandum about one campaign's contributor stored against another
 * campaign's contribution, and both are records a committee keeps.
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
 * Put one Owner and one contribution owing a follow-up into a campaign, the
 * contribution received on a date only that campaign uses, so the page's
 * props say which campaign answered.
 *
 * Named for what it stocks, because a global function cannot be declared twice.
 */
function stockOwedContribution(Tenant $campaign, string $operatorEmail, string $receivedOn): Contribution
{
    tenancy()->initialize($campaign);

    User::factory()->owner()->create(['email' => $operatorEmail]);

    $contribution = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null]))
        ->create(['amount_cents' => 25000, 'received_on' => $receivedOn]);

    tenancy()->end();

    return $contribution;
}

test('a contribution id both campaigns use is answered and recorded against the host\'s campaign only', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $harbor = Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail();
    $ridge = Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail();

    $harborContribution = stockOwedContribution($harbor, 'operator@harbor-cleanup.test', '2026-03-02');
    $ridgeContribution = stockOwedContribution($ridge, 'operator@ridge-restoration.test', '2026-05-11');

    // The premise: the two ids really collide.
    expect($harborContribution->getKey())->toBe($ridgeContribution->getKey());

    $this->post('http://harbor-cleanup.test/login', [
        'email' => 'operator@harbor-cleanup.test',
        'password' => 'password',
    ])->assertRedirect();

    $response = $this->get('http://harbor-cleanup.test/contributions/'.$harborContribution->getKey().'/follow-ups/create')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('contributions/follow-ups/Create')
            ->where('contribution.received_on', '2026-03-02')
            ->where('auth.user.email', 'operator@harbor-cleanup.test')
        );

    expect(json_encode($response->inertiaProps()))->not->toContain('2026-05-11');

    $this->post('http://harbor-cleanup.test/contributions/'.$harborContribution->getKey().'/follow-ups', [
        'requested_on' => '2026-03-10',
        'method' => 'telephone',
        'memo' => 'Harbor called its own contributor.',
    ])->assertRedirect();

    Auth::forgetGuards();

    tenancy()->initialize($harbor);
    $harborMemos = FollowUpRequest::query()->pluck('memo')->all();
    tenancy()->end();

    tenancy()->initialize($ridge);
    $ridgeCount = FollowUpRequest::query()->count();
    tenancy()->end();

    expect($harborMemos)->toBe(['Harbor called its own contributor.'])
        ->and($ridgeCount)->toBe(0);
});
