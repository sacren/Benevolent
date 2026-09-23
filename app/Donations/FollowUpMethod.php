<?php

declare(strict_types=1);

namespace App\Donations;

/**
 * How a best-efforts follow-up request was made (D-113).
 *
 * The page's three ways, and only those
 * (https://www.fec.gov/help-candidates-and-committees/best-efforts-document-receipts/,
 * read 2026-12-15): it *"may be made orally or in writing, including by
 * email"*, *"Mailed requests must be accompanied by a pre-addressed envelope
 * for the response"*, and *"Requests made by telephone must be documented in a
 * memorandum"*. An oral request made in person is not named apart from the
 * telephone, so it is not offered rather than invented. The product records
 * that a request was made. It sends none (D-113: *"recorded only (no mail)"*).
 * Nothing here is legal advice.
 */
enum FollowUpMethod: string
{
    /**
     * By telephone: the memorandum is the record, so one is required.
     */
    case Telephone = 'telephone';

    /**
     * By mail: it meets the rule only with a pre-addressed envelope enclosed.
     */
    case Mail = 'mail';

    /**
     * By email, written by the committee and sent from its own mailbox.
     */
    case Email = 'email';
}
