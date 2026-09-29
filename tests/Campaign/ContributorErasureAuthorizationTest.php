<?php

declare(strict_types=1);

use App\Authorization\Permission;
use App\Donations\ContributorPolicy;
use App\Donations\ReportType;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ReportFiling;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
 * Who may erase a contributor (D-119): an owner's explicit act, and never
 * Staff's.
 *
 * Both roles in every test, and both directions inside one test, for the
 * reason BlastAuthorizationTest gives: a gate denies an ability it has never
 * heard of exactly as it denies one a role was refused, so a Staff refusal is
 * evidence only beside the Owner allow made the same way.
 */

test('the roles disagree about erasing contributors, and both directions are pinned', function (): void {
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();

    expect($owner->can(Permission::EraseContributors->value))->toBeTrue()
        ->and(Gate::forUser($owner)->allows(Permission::EraseContributors->value))->toBeTrue()
        ->and($staff->can(Permission::EraseContributors->value))->toBeFalse()
        ->and(Gate::forUser($staff)->denies(Permission::EraseContributors->value))->toBeTrue();
});

test('a contributor is governed by its policy, which answers deletion from the permission', function (): void {
    // Without #[UsePolicy] on the model the gate finds no policy and refuses
    // both roles, which the Owner line turns red; a policy answering from a
    // permission Staff holds turns the Staff line red.
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->create();
    $contributor = Contributor::factory()->create();

    expect(Gate::getPolicyFor(Contributor::class))->toBeInstanceOf(ContributorPolicy::class)
        ->and(Gate::forUser($owner)->allows('delete', $contributor))->toBeTrue()
        ->and(Gate::forUser($staff)->denies('delete', $contributor))->toBeTrue();
});

test('a staff operator cannot erase even an erasable contributor, and nothing is deleted', function (): void {
    // Erasable, so the refusal below is the role's and not the rule's.
    ReportFiling::factory()->create([
        'report_type' => ReportType::AprilQuarterly,
        'close_of_books' => '2025-03-31',
        'filed_on' => '2025-04-15',
    ]);
    $contributor = Contributor::factory()->create();
    $contribution = Contribution::factory()->for($contributor)->create(['received_on' => '2025-02-10']);
    $this->travelTo('2028-04-16 12:00:00');

    $this->actingAs(User::factory()->create())
        ->delete($this->campaignUrl('contributors/'.$contributor->getKey()))
        ->assertForbidden();

    $this->assertModelExists($contributor);
    $this->assertModelExists($contribution);
});

test('a guest is sent to sign in', function (): void {
    $contributor = Contributor::factory()->create();

    $this->delete($this->campaignUrl('contributors/'.$contributor->getKey()))
        ->assertRedirect(route('login'));

    $this->assertModelExists($contributor);
});
