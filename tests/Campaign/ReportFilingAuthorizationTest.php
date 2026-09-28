<?php

declare(strict_types=1);

use App\Donations\ReportFilingPolicy;
use App\Models\ReportFiling;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
 * Who may see and record the campaign's report filings (D-116): whoever may
 * record contributions, so owners do and Staff do not.
 *
 * Both roles in every test, for the reason ContributionAuthorizationTest
 * gives: a gate denies an ability it has never heard of exactly as it denies
 * one a role was refused.
 */

test('a report filing is governed by its policy, which answers both abilities from the permission to record contributions', function (): void {
    // Without #[UsePolicy] on the model the gate finds no policy and refuses
    // both roles, which the Owner lines turn red.
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();

    expect(Gate::getPolicyFor(ReportFiling::class))->toBeInstanceOf(ReportFilingPolicy::class)
        ->and(Gate::forUser($owner)->allows('viewAny', ReportFiling::class))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('create', ReportFiling::class))->toBeTrue()
        ->and(Gate::forUser($staff)->denies('viewAny', ReportFiling::class))->toBeTrue()
        ->and(Gate::forUser($staff)->denies('create', ReportFiling::class))->toBeTrue();
});

test('an owner reaches the filing pages and records one, and staff are refused every one of them', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();
    $filing = ['report_type' => 'april_quarterly', 'close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15'];

    $this->actingAs($owner)->get($this->campaignUrl('report-filings'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('report-filings/Index'));
    $this->actingAs($owner)->get($this->campaignUrl('report-filings/create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('report-filings/Create'));

    $this->actingAs($staff)->get($this->campaignUrl('report-filings'))->assertForbidden();
    $this->actingAs($staff)->get($this->campaignUrl('report-filings/create'))->assertForbidden();
    $this->actingAs($staff)->post($this->campaignUrl('report-filings'), $filing)->assertForbidden();

    expect(ReportFiling::query()->count())->toBe(0);

    // The same filing, from the owner, is recorded: so the refusal above was
    // the role's, not the request's.
    $this->actingAs($owner)->post($this->campaignUrl('report-filings'), $filing)
        ->assertRedirect(route('report-filings.index'));

    expect(ReportFiling::query()->count())->toBe(1);
});

test('a guest is sent to sign in', function (): void {
    $this->get($this->campaignUrl('report-filings'))->assertRedirect(route('login'));
});
