<?php

declare(strict_types=1);

use App\Donations\FollowUpRequestPolicy;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\FollowUpRequest;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
 * Who may record a best-efforts follow-up request (D-113): whoever may record
 * contributions, so owners do and Staff do not.
 *
 * Both roles in every test, for the reason ContributionAuthorizationTest
 * gives: a gate denies an ability it has never heard of exactly as it denies
 * one a role was refused.
 */

test('a follow-up request is governed by its policy, which answers from the permission to record contributions', function (): void {
    // Without #[UsePolicy] on the model the gate finds no policy and refuses
    // both roles, which the Owner line turns red.
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();

    expect(Gate::getPolicyFor(FollowUpRequest::class))->toBeInstanceOf(FollowUpRequestPolicy::class)
        ->and(Gate::forUser($owner)->allows('create', FollowUpRequest::class))->toBeTrue()
        ->and(Gate::forUser($staff)->denies('create', FollowUpRequest::class))->toBeTrue();
});

test('an owner reaches the follow-up form, and staff are refused it and cannot record one', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();
    $contribution = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null]))
        ->create(['amount_cents' => 25000, 'received_on' => '2026-03-02']);
    $form = $this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups/create');
    $store = $this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups');
    $request = ['requested_on' => '2026-03-10', 'method' => 'email'];

    $this->actingAs($owner)->get($form)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('contributions/follow-ups/Create'));

    $this->actingAs($staff)->get($form)->assertForbidden();
    $this->actingAs($staff)->post($store, $request)->assertForbidden();

    expect(FollowUpRequest::query()->count())->toBe(0);

    // The same request, from the owner, is recorded: so the refusal above was
    // the role's, not the request's.
    $this->actingAs($owner)->post($store, $request)->assertRedirect(route('contributions.index'));

    expect(FollowUpRequest::query()->count())->toBe(1);
});

test('a guest is sent to sign in', function (): void {
    $contribution = Contribution::factory()->create();

    $this->get($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups/create'))
        ->assertRedirect(route('login'));
});
