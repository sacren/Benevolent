<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\ContributionCorrection;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
 * Who may correct a contribution (D-138): whoever may record one, so owners do
 * and Staff do not. Both roles in every test, for the reason
 * ContributionAuthorizationTest gives.
 */

test('correcting is the contribution policy\'s update, which answers from the permission to record', function (): void {
    $contribution = Contribution::factory()->create();

    expect(Gate::forUser(User::factory()->owner()->create())->allows('update', $contribution))->toBeTrue()
        ->and(Gate::forUser(User::factory()->create())->denies('update', $contribution))->toBeTrue();
});

test('an owner reaches the correction form, and staff are refused it and cannot correct', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();
    $contribution = Contribution::factory()->create(['amount_cents' => 2500, 'received_on' => '2026-06-01']);
    $form = $this->campaignUrl('contributions/'.$contribution->getKey().'/corrections/create');
    $store = $this->campaignUrl('contributions/'.$contribution->getKey().'/corrections');
    $right = ['amount' => '250.00', 'received_on' => '2026-06-01'];

    $this->actingAs($owner)->get($form)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('contributions/corrections/Create'));

    $this->actingAs($staff)->get($form)->assertForbidden();
    $this->actingAs($staff)->post($store, $right)->assertForbidden();

    expect(ContributionCorrection::query()->count())->toBe(0)
        ->and($contribution->fresh()?->amount_cents)->toBe(2500);

    // The same correction, from the owner, is made: so the refusal above was
    // the role's, not the correction's.
    $this->actingAs($owner)->post($store, $right)->assertRedirect(route('contributions.index'));

    expect(ContributionCorrection::query()->count())->toBe(1)
        ->and($contribution->fresh()?->amount_cents)->toBe(25000);
});

test('a guest is sent to sign in', function (): void {
    $contribution = Contribution::factory()->create();

    $this->get($this->campaignUrl('contributions/'.$contribution->getKey().'/corrections/create'))
        ->assertRedirect(route('login'));
});
