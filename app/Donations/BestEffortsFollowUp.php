<?php

declare(strict_types=1);

namespace App\Donations;

use DateTimeImmutable;

/**
 * When a contribution's best-efforts follow-up request is due, and whether a
 * recorded request met the rule: the rule the third donations slice computes
 * (D-113).
 *
 * Read at Phase 13 Step 2 (2026-12-15) and again on 2026-12-25 from
 * https://www.fec.gov/help-candidates-and-committees/best-efforts-document-receipts/,
 * section "Requirements for all committees": "the committee must make at least
 * one request for the information after the contribution is received. This
 * follow-up request must be made for any solicited or unsolicited contribution
 * that exceeds the $200 threshold and lack the necessary information." "The
 * request must be made within 30 days of receipt of the contribution"; "Mailed
 * requests must be accompanied by a pre-addressed envelope for the response."
 * (11 CFR 104.7(b)(2)).
 *
 * **Whether a contribution owes one is App\Models\Contribution::owesFollowUp()'s
 * question**: over $200 in the House election cycle (the same page's section
 * "Candidate committees": "more than $200 during the election cycle"; D-122),
 * with the occupation or the employer missing, which is the only information
 * the schema lets be missing. **Thirty days, not a month**, counted from the
 * date of receipt, so the thirtieth day after it is the last day a request
 * meets the rule. **A request that does not meet the rule is still recorded**,
 * and it is shown as not meeting it: a late request, or a mailed one without
 * an envelope.
 * **An answer that supplied everything missing within the thirty days, before
 * any request met the rule, reads as `answered`** (D-130): there is nothing
 * left to request. That is the product's own reading of "to obtain the missing
 * information" (11 CFR 104.7(b)(2)); nothing read speaks to it.
 * **A request dated before the receipt does not meet the rule** (D-141),
 * because the rule asks for "at least one effort after the receipt of the
 * contribution" (11 CFR 104.7(b)(2), read 2026-12-28); one made on the day of
 * receipt does, since which came first is not recorded. The form refuses such
 * a request (App\Http\Requests\Donations\RecordFollowUpRequest), so only a
 * date of receipt corrected afterwards leaves one here. A telephone request
 * without the memorandum it needs is refused there too, and never reaches
 * here. The request's content ("clear and conspicuous", no additional
 * solicitation) cannot be read by the product and is not judged. Nothing here
 * is legal advice.
 */
final class BestEffortsFollowUp
{
    /**
     * "within 30 days of receipt of the contribution".
     */
    public const int DAYS = 30;

    /**
     * The contribution's due date and follow-up status, and whether each
     * recorded request met the rule, in the order given.
     *
     * The status is `not_owed` when the contribution needs no follow-up; `met`
     * when a request met the rule; `answered` when the missing information had
     * all arrived by the due date; otherwise `due` through the due date and
     * `missed` after it.
     *
     * @param  string  $receivedOn  the contribution's date of receipt, `Y-m-d`
     * @param  bool  $owed  whether the contribution owes a request (App\Models\Contribution::owesFollowUp())
     * @param  list<array{requested_on: string, method: FollowUpMethod, envelope_enclosed: bool|null}>  $requests
     * @param  string  $today  the date the status is read on, `Y-m-d`
     * @param  string|null  $completedOn  the day the last missing disclosure arrived, `Y-m-d`, or null while one is missing (App\Models\Contributor::completedOn())
     * @return array{follow_up_due_by: string|null, follow_up: 'not_owed'|'due'|'met'|'answered'|'missed', requests_meeting_the_rule: list<bool>}
     */
    public static function of(string $receivedOn, bool $owed, array $requests, string $today, ?string $completedOn = null): array
    {
        if (! $owed) {
            return [
                'follow_up_due_by' => null,
                'follow_up' => 'not_owed',
                'requests_meeting_the_rule' => array_map(fn (array $request): bool => false, $requests),
            ];
        }

        $dueBy = (new DateTimeImmutable($receivedOn))->modify('+'.self::DAYS.' days')->format('Y-m-d');

        $meeting = array_map(
            fn (array $request): bool => $request['requested_on'] >= $receivedOn
                && $request['requested_on'] <= $dueBy
                && ($request['method'] !== FollowUpMethod::Mail || $request['envelope_enclosed'] === true),
            $requests,
        );

        return [
            'follow_up_due_by' => $dueBy,
            'follow_up' => match (true) {
                in_array(true, $meeting, true) => 'met',
                $completedOn !== null && $completedOn <= $dueBy => 'answered',
                $today <= $dueBy => 'due',
                default => 'missed',
            },
            'requests_meeting_the_rule' => $meeting,
        ];
    }
}
