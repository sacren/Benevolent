<?php

declare(strict_types=1);

use App\Models\ReportFiling;
use App\Models\ReportFilingCorrection;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
 * Who may correct a report filing (D-149): whoever may record one, so owners
 * do and Staff do not. Both roles in every test, for the reason
 * ContributionAuthorizationTest gives.
 */

test('correcting is the filing policy\'s update, which answers from the permission to record', function (): void {
    $filing = ReportFiling::factory()->create();

    expect(Gate::forUser(User::factory()->owner()->create())->allows('update', $filing))->toBeTrue()
        ->and(Gate::forUser(User::factory()->create())->denies('update', $filing))->toBeTrue();
});

test('an owner reaches the correction form, and staff are refused it and cannot correct', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();
    $filing = ReportFiling::factory()->create(['close_of_books' => '2026-03-31', 'filed_on' => '2026-04-05']);
    $form = $this->campaignUrl('report-filings/'.$filing->getKey().'/corrections/create');
    $store = $this->campaignUrl('report-filings/'.$filing->getKey().'/corrections');
    $right = ['report_type' => 'april_quarterly', 'close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15'];

    $this->actingAs($owner)->get($form)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('report-filings/corrections/Create'));

    $this->actingAs($staff)->get($form)->assertForbidden();
    $this->actingAs($staff)->post($store, $right)->assertForbidden();

    expect(ReportFilingCorrection::query()->count())->toBe(0)
        ->and($filing->fresh()?->filed_on->format('Y-m-d'))->toBe('2026-04-05');

    // The same correction, from the owner, is made: so the refusal above was
    // the role's, not the correction's.
    $this->actingAs($owner)->post($store, $right)->assertRedirect(route('report-filings.index'));

    expect(ReportFilingCorrection::query()->count())->toBe(1)
        ->and($filing->fresh()?->filed_on->format('Y-m-d'))->toBe('2026-04-15');
});

test('a guest is sent to sign in', function (): void {
    $filing = ReportFiling::factory()->create();

    $this->get($this->campaignUrl('report-filings/'.$filing->getKey().'/corrections/create'))
        ->assertRedirect(route('login'));
});
