<?php

declare(strict_types=1);

use App\Donations\BestEffortsFollowUp;
use App\Donations\FollowUpMethod;

/*
 * The rule the third donations slice computes (D-113): a contribution that
 * "exceeds the $200 threshold and lack[s] the necessary information" owes "at
 * least one request for the information after the contribution is received",
 * and "The request must be made within 30 days of receipt of the
 * contribution"; "Mailed requests must be accompanied by a pre-addressed
 * envelope for the response"
 * (https://www.fec.gov/help-candidates-and-committees/best-efforts-document-receipts/,
 * section "Requirements for all committees", read 2026-12-15). Whether a
 * contribution owes one is App\Models\Contribution::owesFollowUp()'s question,
 * answered from the election-cycle total (D-122) and proven in
 * tests/Campaign/FollowUpRecordingTest.php, so it arrives here as a boolean.
 *
 * A complete answer that arrived within the thirty days, before any request met
 * the rule, reads `answered` (D-130), the product's own reading: nothing read
 * speaks to information that arrives before it is asked for.
 *
 * The rule discriminates on seven things, and every one has a fixture on each
 * side: owed against not owed, a request on the day of receipt against the day
 * before it, the thirtieth day against the thirty-first (for the request and
 * for today), thirty days against a month (across February, in
 * a common year and a leap year), a mailed request with an envelope against one
 * without, one timely request among late ones against late ones only, and an
 * answer complete by the thirtieth day against one complete after it.
 * Nothing here is legal advice.
 */

/**
 * @return array{requested_on: string, method: FollowUpMethod, envelope_enclosed: bool|null}
 */
function followUpRequest(string $requestedOn, FollowUpMethod $method = FollowUpMethod::Telephone, ?bool $envelopeEnclosed = null): array
{
    return [
        'requested_on' => $requestedOn,
        'method' => $method,
        'envelope_enclosed' => $envelopeEnclosed,
    ];
}

test('a contribution that owes no follow-up has no due date, whatever was recorded against it', function (): void {
    expect(BestEffortsFollowUp::of('2026-03-01', false, [followUpRequest('2026-03-02')], '2026-06-01'))->toBe([
        'follow_up_due_by' => null,
        'follow_up' => 'not_owed',
        'requests_meeting_the_rule' => [false],
    ]);
});

test('the follow-up is due on the thirtieth day after receipt, counted in days rather than months', function (string $receivedOn, string $dueBy): void {
    expect(BestEffortsFollowUp::of($receivedOn, true, [], $receivedOn)['follow_up_due_by'])->toBe($dueBy);
})->with([
    'inside one month' => ['2026-03-01', '2026-03-31'],
    // A "one month later" rule would give 2026-02-28 or 2026-03-03.
    'across February in a common year' => ['2026-01-31', '2026-03-02'],
    // 2028 is a leap year, inside the shipped 2028 House cycle.
    'across February in a leap year' => ['2028-02-01', '2028-03-02'],
]);

test('with no request recorded, the follow-up is due through the thirtieth day and missed on the thirty-first', function (string $today, string $status): void {
    expect(BestEffortsFollowUp::of('2026-03-01', true, [], $today)['follow_up'])->toBe($status);
})->with([
    'the day of receipt' => ['2026-03-01', 'due'],
    'the thirtieth day' => ['2026-03-31', 'due'],
    'the thirty-first day' => ['2026-04-01', 'missed'],
]);

test('a request made from the day of receipt through the thirtieth day meets the rule, and one outside them does not', function (string $requestedOn, bool $meets, string $status): void {
    expect(BestEffortsFollowUp::of('2026-03-01', true, [followUpRequest($requestedOn)], '2026-06-01'))->toBe([
        'follow_up_due_by' => '2026-03-31',
        'follow_up' => $status,
        'requests_meeting_the_rule' => [$meets],
    ]);
})->with([
    // Only a date of receipt corrected later can leave one behind (D-141).
    'the day before receipt' => ['2026-02-28', false, 'missed'],
    'the day of receipt' => ['2026-03-01', true, 'met'],
    'the thirtieth day' => ['2026-03-31', true, 'met'],
    'the thirty-first day' => ['2026-04-01', false, 'missed'],
]);

test('a mailed request meets the rule only with a pre-addressed envelope; email and telephone need none', function (FollowUpMethod $method, ?bool $envelopeEnclosed, bool $meets): void {
    $result = BestEffortsFollowUp::of('2026-03-01', true, [followUpRequest('2026-03-10', $method, $envelopeEnclosed)], '2026-03-15');

    expect($result['requests_meeting_the_rule'])->toBe([$meets])
        // Still inside the thirty days, so a request that does not meet the
        // rule leaves the follow-up due rather than missed.
        ->and($result['follow_up'])->toBe($meets ? 'met' : 'due');
})->with([
    'mail with an envelope' => [FollowUpMethod::Mail, true, true],
    'mail without an envelope' => [FollowUpMethod::Mail, false, false],
    'email' => [FollowUpMethod::Email, null, true],
    'telephone' => [FollowUpMethod::Telephone, null, true],
]);

test('one timely request among late ones meets the rule, and late ones alone do not', function (): void {
    $lateOnly = BestEffortsFollowUp::of('2026-03-01', true, [
        followUpRequest('2026-04-01'),
        followUpRequest('2026-04-15', FollowUpMethod::Email),
    ], '2026-06-01');
    // The timely request sits between two that fail, so neither the first nor
    // the last request alone can decide the status.
    $oneTimely = BestEffortsFollowUp::of('2026-03-01', true, [
        followUpRequest('2026-04-01'),
        followUpRequest('2026-03-25', FollowUpMethod::Email),
        followUpRequest('2026-03-20', FollowUpMethod::Mail, false),
    ], '2026-06-01');

    expect($lateOnly['follow_up'])->toBe('missed')
        ->and($lateOnly['requests_meeting_the_rule'])->toBe([false, false])
        ->and($oneTimely['follow_up'])->toBe('met')
        ->and($oneTimely['requests_meeting_the_rule'])->toBe([false, true, false]);
});

test('a complete answer by the thirtieth day reads answered, and one after it leaves the follow-up missed', function (string $completedOn, string $status): void {
    expect(BestEffortsFollowUp::of('2026-03-01', true, [], '2026-06-01', $completedOn)['follow_up'])->toBe($status);
})->with([
    'the day of receipt' => ['2026-03-01', 'answered'],
    'the thirtieth day' => ['2026-03-31', 'answered'],
    'the thirty-first day' => ['2026-04-01', 'missed'],
]);

test('a request that met the rule still reads met after the answer, and one that did not leaves it answered', function (): void {
    $timely = BestEffortsFollowUp::of('2026-03-01', true, [followUpRequest('2026-03-05')], '2026-06-01', '2026-03-10');
    $noEnvelope = BestEffortsFollowUp::of('2026-03-01', true, [followUpRequest('2026-03-05', FollowUpMethod::Mail, false)], '2026-06-01', '2026-03-10');

    expect($timely['follow_up'])->toBe('met')
        ->and($timely['requests_meeting_the_rule'])->toBe([true])
        ->and($noEnvelope['follow_up'])->toBe('answered')
        ->and($noEnvelope['requests_meeting_the_rule'])->toBe([false]);
});
