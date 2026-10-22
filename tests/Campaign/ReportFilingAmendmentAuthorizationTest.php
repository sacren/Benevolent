<?php

declare(strict_types=1);

use App\Models\ReportFiling;
use App\Models\ReportFilingAmendment;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
 * Who may record that a report was filed again to amend it (D-156): whoever
 * may record the filing, so owners do and Staff do not. Both roles in every
 * test, for the reason ContributionAuthorizationTest gives.
 */

test('recording an amended report is the filing policy\'s amend, which answers from the permission to record', function (): void {
    $filing = ReportFiling::factory()->create();

    expect(Gate::forUser(User::factory()->owner()->create())->allows('amend', $filing))->toBeTrue()
        ->and(Gate::forUser(User::factory()->create())->denies('amend', $filing))->toBeTrue();
});

test('an owner reaches the amended report form, and staff are refused it and cannot record one', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();
    $filing = ReportFiling::factory()->create(['close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15']);
    $form = $this->campaignUrl('report-filings/'.$filing->getKey().'/amendments/create');
    $store = $this->campaignUrl('report-filings/'.$filing->getKey().'/amendments');

    $this->actingAs($owner)->get($form)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('report-filings/amendments/Create'));

    $this->actingAs($staff)->get($form)->assertForbidden();
    $this->actingAs($staff)->post($store, ['filed_on' => '2026-05-20'])->assertForbidden();

    expect(ReportFilingAmendment::query()->count())->toBe(0);

    // The same day, from the owner, is recorded: so the refusal above was the
    // role's, not the day's.
    $this->actingAs($owner)->post($store, ['filed_on' => '2026-05-20'])->assertRedirect(route('report-filings.index'));

    expect(ReportFilingAmendment::query()->count())->toBe(1);
});

test('a guest is sent to sign in', function (): void {
    $filing = ReportFiling::factory()->create();

    $this->get($this->campaignUrl('report-filings/'.$filing->getKey().'/amendments/create'))
        ->assertRedirect(route('login'));
});
