<?php

declare(strict_types=1);

use App\Donations\FollowUpMethod;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\FollowUpRequest;
use App\Models\Supporter;
use App\Models\User;

/*
 * What erasing a supporter does to a contributor who is the same person (D-103).
 *
 * The answer is nothing, and this file pins it: a contributor is a record an
 * owner entered apart from the supporter list (D-101), kept because a committee
 * keeps its records of receipts "for three years from the filing date of the
 * report to which they relate" (fec.gov, Keeping records, read 2026-12-01). So
 * the product's guarantee narrows to *nothing the supporter row brought
 * survives*: the address and the token go, and the name and the mailing
 * address the owner typed stay in `contributors`. Nothing here is legal advice.
 *
 * **This guard asserts that the person remains, so it is a tripwire as well as
 * a guard** (D-103's accepted cost): a later change that makes erasure reach
 * contributors reddens it, and should, because that change is the user's
 * decision to make, against deferral 37's trigger.
 *
 * The fixture shares a name and a ZIP between the two records on purpose: with
 * only one of them holding the name, "the supporter's name is gone" and "the
 * name is gone" would be the same assertion (Blueprint §3, the sixth blind spot).
 */

test('erasing a supporter who also contributed removes what the supporter row brought and keeps the contributor\'s record', function (): void {
    $supporter = Supporter::factory()->create([
        'name' => 'Imogen Threadneedle',
        'email' => 'imogen.threadneedle@example.test',
        'postcode' => '02139',
    ]);
    // The database mints the token (its column default), so it is read back
    // rather than taken from the model the factory returned.
    $token = $supporter->fresh()->unsubscribe_token;
    $contributor = Contributor::factory()->create([
        'name' => 'Imogen Threadneedle',
        'mailing_address' => '41 Elm Street, Cambridge, MA 02139',
    ]);
    $contribution = Contribution::factory()->for($contributor)->create();

    // Present before the deletion, in both records, so an answer below is the
    // deletion rather than a search that could find nothing.
    expect(campaignColumnsHolding('Imogen Threadneedle'))->toBe(['contributors.name', 'supporters.name'])
        ->and(campaignColumnsHolding('imogen.threadneedle@example.test'))->toBe(['supporters.email'])
        ->and(campaignColumnsHolding($token))->toBe(['supporters.unsubscribe_token']);

    $this->actingAs(User::factory()->owner()->create())
        ->delete($this->campaignUrl('/supporters/'.$supporter->getKey()))
        ->assertRedirect(route('supporters.index'));

    expect(campaignColumnsHolding('imogen.threadneedle@example.test'))->toBe([])
        ->and(campaignColumnsHolding($token))->toBe([])
        ->and(campaignColumnsHolding('Imogen Threadneedle'))->toBe(['contributors.name'])
        ->and(campaignColumnsHolding('41 Elm Street'))->toBe(['contributors.mailing_address']);
    $this->assertModelExists($contributor);
    $this->assertModelExists($contribution);
});

test('erasing a supporter who also contributed leaves a follow-up memorandum naming them, beside the contributor\'s record', function (): void {
    // The homes of a person, redone by running a deletion and counting rows
    // (D-113). A follow-up memorandum is free text an owner wrote about the
    // contributor, so it can name them, and it is a record the committee keeps
    // ("Committees must retain records of follow-up requests"). Erasing the
    // supporter reaches neither the contributor nor the memorandum, and this
    // pins that the memorandum is the one new home.
    $supporter = Supporter::factory()->create([
        'name' => 'Imogen Threadneedle',
        'email' => 'imogen.threadneedle@example.test',
    ]);
    $contributor = Contributor::factory()->create(['name' => 'Imogen Threadneedle', 'employer' => null]);
    $contribution = Contribution::factory()->for($contributor)->create(['amount_cents' => 25000]);
    $request = FollowUpRequest::factory()->for($contribution)->create([
        'method' => FollowUpMethod::Telephone,
        'memo' => 'Called Imogen Threadneedle; employer to follow by mail.',
    ]);

    expect(campaignColumnsHolding('Imogen Threadneedle'))
        ->toBe(['contributors.name', 'follow_up_requests.memo', 'supporters.name']);

    $this->actingAs(User::factory()->owner()->create())
        ->delete($this->campaignUrl('/supporters/'.$supporter->getKey()))
        ->assertRedirect(route('supporters.index'));

    expect(campaignColumnsHolding('imogen.threadneedle@example.test'))->toBe([])
        ->and(campaignColumnsHolding('Imogen Threadneedle'))->toBe(['contributors.name', 'follow_up_requests.memo']);
    $this->assertModelExists($request);
});
