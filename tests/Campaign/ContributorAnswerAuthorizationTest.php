<?php

declare(strict_types=1);

use App\Donations\ContributorAnswerPolicy;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
 * Who may record a donor's answer (D-121): whoever may record contributions,
 * so owners do and Staff do not. Both roles in every test, for the reason
 * ContributionAuthorizationTest gives.
 */

test('an answer is governed by its policy, which answers from the permission to record contributions', function (): void {
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();

    expect(Gate::getPolicyFor(ContributorAnswer::class))->toBeInstanceOf(ContributorAnswerPolicy::class)
        ->and(Gate::forUser($owner)->allows('create', ContributorAnswer::class))->toBeTrue()
        ->and(Gate::forUser($staff)->denies('create', ContributorAnswer::class))->toBeTrue();
});

test('an owner reaches the answer form, and staff are refused it and cannot record one', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();
    $contributor = Contributor::factory()->create(['employer' => null]);
    $form = $this->campaignUrl('contributors/'.$contributor->getKey().'/answers/create');
    $store = $this->campaignUrl('contributors/'.$contributor->getKey().'/answers');
    $answer = ['received_on' => '2026-03-15', 'employer' => 'Riverside Hospital'];

    $this->actingAs($owner)->get($form)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('contributors/answers/Create'));

    $this->actingAs($staff)->get($form)->assertForbidden();
    $this->actingAs($staff)->post($store, $answer)->assertForbidden();

    expect(ContributorAnswer::query()->count())->toBe(0);

    // The same answer, from the owner, is recorded: so the refusal above was
    // the role's, not the answer's.
    $this->actingAs($owner)->post($store, $answer)->assertRedirect(route('contributions.index'));

    expect(ContributorAnswer::query()->count())->toBe(1);
});

test('a guest is sent to sign in', function (): void {
    $contributor = Contributor::factory()->create();

    $this->get($this->campaignUrl('contributors/'.$contributor->getKey().'/answers/create'))
        ->assertRedirect(route('login'));
});
