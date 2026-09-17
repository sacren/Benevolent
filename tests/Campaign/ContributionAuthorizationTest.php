<?php

declare(strict_types=1);

use App\Authorization\Permission;
use App\Donations\ContributionPolicy;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
 * Who may see and record the contributions a campaign received (D-101):
 * owners record and list, Staff neither.
 *
 * Both roles in every test, and both directions inside one test, for the
 * reason BlastAuthorizationTest gives: a gate denies an ability it has never
 * heard of exactly as it denies one a role was refused, so a Staff refusal is
 * evidence only beside the Owner allow made the same way.
 */

test('the roles disagree about recording contributions, and both directions are pinned', function (): void {
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();

    expect($owner->can(Permission::RecordContributions->value))->toBeTrue()
        ->and(Gate::forUser($owner)->allows(Permission::RecordContributions->value))->toBeTrue()
        ->and($staff->can(Permission::RecordContributions->value))->toBeFalse()
        ->and(Gate::forUser($staff)->denies(Permission::RecordContributions->value))->toBeTrue();
});

test('a contribution is governed by its policy, which answers both abilities from the permission', function (): void {
    // The wiring half: without #[UsePolicy] on the model the gate finds no
    // policy, and every ability against a Contribution is refused for both
    // roles -- which the Owner lines turn red. A policy answering from a
    // permission Staff holds turns the Staff lines red.
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();

    expect(Gate::getPolicyFor(Contribution::class))->toBeInstanceOf(ContributionPolicy::class)
        ->and(Gate::forUser($owner)->allows('viewAny', Contribution::class))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('create', Contribution::class))->toBeTrue()
        ->and(Gate::forUser($staff)->denies('viewAny', Contribution::class))->toBeTrue()
        ->and(Gate::forUser($staff)->denies('create', Contribution::class))->toBeTrue();
});

test('an owner reaches the contribution pages, and staff are refused every one of them', function (): void {
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();

    $this->actingAs($owner)->get($this->campaignUrl('contributions'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('contributions/Index'));
    $this->actingAs($owner)->get($this->campaignUrl('contributions/create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('contributions/Create'));

    $this->actingAs($staff)->get($this->campaignUrl('contributions'))->assertForbidden();
    $this->actingAs($staff)->get($this->campaignUrl('contributions/create'))->assertForbidden();
});

test('a staff operator cannot record a contribution, and nothing is written', function (): void {
    $staff = User::factory()->create();

    $this->actingAs($staff)->post($this->campaignUrl('contributions'), [
        'name' => 'Jordan Refused',
        'mailing_address' => '12 Elm Street, Springfield, IL 62701',
        'amount' => '50.00',
        'received_on' => '2025-05-01',
    ])->assertForbidden();

    expect(Contributor::query()->count())->toBe(0)
        ->and(Contribution::query()->count())->toBe(0);
});

test('a guest is sent to sign in', function (): void {
    $this->get($this->campaignUrl('contributions'))->assertRedirect(route('login'));
});
