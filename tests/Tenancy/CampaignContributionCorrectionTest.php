<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\ContributionCorrection;
use App\Models\Contributor;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * What correcting a contribution needs two campaigns, two connections or a
 * real session to show (D-140).
 *
 * A contribution's id restarts at 1 in every campaign, so the Host header must
 * say whose money is changed. A correction locks the donor's record first, as
 * the erasure does, asked here with a second connection holding that lock, for
 * CampaignGovernanceLockTest's reason. And a refused form is kept in the
 * central `sessions` table, outside every campaign's erasure.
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
 * Put one Owner and one $25 contribution into a campaign.
 */
function stockMistypedContribution(string $slug, string $donor): Contribution
{
    tenancy()->initialize(Tenant::query()->where('slug', $slug)->firstOrFail());

    User::factory()->owner()->create(['email' => "operator@$slug.test"]);
    $contribution = Contribution::factory()->for(Contributor::factory()->create(['name' => $donor]))
        ->create(['amount_cents' => 2500, 'received_on' => '2026-06-01']);

    tenancy()->end();

    return $contribution;
}

test('a contribution id both campaigns use is corrected in the host\'s campaign only, and one it lacks is not found', function (): void {
    $harbor = stockMistypedContribution('harbor-cleanup', 'Harriet Harbor');
    $ridge = stockMistypedContribution('ridge-restoration', 'Rufus Ridge');
    tenancy()->initialize(Tenant::query()->where('slug', 'ridge-restoration')->firstOrFail());
    $ridgeAlone = Contribution::factory()->create();
    tenancy()->end();

    // The premise: the two ids really collide, and the third does not.
    expect($harbor->getKey())->toBe($ridge->getKey())
        ->and($ridgeAlone->getKey())->not->toBe($harbor->getKey());

    $this->post('http://harbor-cleanup.test/login', ['email' => 'operator@harbor-cleanup.test', 'password' => 'password'])->assertRedirect();

    $this->get("http://harbor-cleanup.test/contributions/{$harbor->getKey()}/corrections/create")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('contribution.contributor_name', 'Harriet Harbor'));

    $right = ['amount' => '250', 'received_on' => '2026-06-01'];
    $this->post("http://harbor-cleanup.test/contributions/{$harbor->getKey()}/corrections", $right)->assertRedirect()->assertSessionHasNoErrors();
    $this->get("http://harbor-cleanup.test/contributions/{$ridgeAlone->getKey()}/corrections/create")->assertNotFound();
    $this->post("http://harbor-cleanup.test/contributions/{$ridgeAlone->getKey()}/corrections", $right)->assertNotFound();

    Auth::forgetGuards();
    $held = [];
    foreach (['harbor-cleanup', 'ridge-restoration'] as $slug) {
        tenancy()->initialize(Tenant::query()->where('slug', $slug)->firstOrFail());
        $held[$slug] = [Contribution::query()->findOrFail($harbor->getKey())->amount_cents, ContributionCorrection::query()->count()];
        tenancy()->end();
    }

    expect($held)->toBe(['harbor-cleanup' => [25000, 1], 'ridge-restoration' => [2500, 0]]);
});

test('a correction waits for whoever holds the donor\'s record, and then goes through', function (): void {
    $contribution = stockMistypedContribution('harbor-cleanup', 'Harriet Harbor');
    tenancy()->initialize(Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail());
    config(['database.connections.rival' => config('database.connections.tenant')]);

    // The rival is part-way through erasing the donor: ContributorController
    // locks this row, then reads how long the records are kept.
    DB::connection('rival')->beginTransaction();
    DB::connection('rival')->table('contributors')->where('id', $contribution->contributor_id)->lockForUpdate()->first();
    DB::connection('tenant')->statement("set lock_timeout = '300ms'");

    try {
        // 55P03, lock_not_available: it asked for the lock and was made to wait.
        expect(fn () => Contribution::query()->findOrFail($contribution->getKey())->correct(25000, '2026-06-01'))
            ->toThrow(function (QueryException $exception): void {
                expect($exception->getCode())->toBe('55P03')
                    ->and($exception->getSql())->toContain('"contributors"');
            });
        expect(ContributionCorrection::query()->count())->toBe(0);
    } finally {
        DB::connection('rival')->rollBack();
        DB::purge('rival');
        DB::connection('tenant')->statement('set lock_timeout = 0');
    }

    expect(Contribution::query()->findOrFail($contribution->getKey())->correct(25000, '2026-06-01'))->toBeTrue()
        ->and(ContributionCorrection::query()->count())->toBe(1);
});

test('a refused correction leaves the amount in the central session and not the donor', function (): void {
    // Production keeps sessions in the central database; the suite's own array
    // driver would hide what is written there.
    config(['session.driver' => 'database']);
    $contribution = stockMistypedContribution('harbor-cleanup', 'Harriet Quillfeather');
    $this->post('http://harbor-cleanup.test/login', ['email' => 'operator@harbor-cleanup.test', 'password' => 'password'])->assertRedirect();

    // The login's cookie, as a browser sends it: without it the request would
    // start a session of its own, and one test keeps one session handler,
    // which would then update a row that is not there.
    $this->withCookie((string) config('session.cookie'), app('session.store')->getId())
        ->from("http://harbor-cleanup.test/contributions/{$contribution->getKey()}/corrections/create")
        ->post("http://harbor-cleanup.test/contributions/{$contribution->getKey()}/corrections", ['amount' => '31.4159', 'received_on' => '2026-06-01'])
        ->assertInvalid(['amount']);

    tenancy()->end();
    $payloads = DB::table('sessions')->pluck('payload')->map(fn (string $payload): string => (string) base64_decode($payload))->implode("\n");

    // The refused amount is there, so the search reads what was written.
    expect($payloads)->toContain('31.4159')
        ->not->toContain('Quillfeather');
});
