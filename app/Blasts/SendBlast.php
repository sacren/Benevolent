<?php

declare(strict_types=1);

namespace App\Blasts;

use App\Models\Blast;
use App\Models\ProviderMessage;
use App\Models\Supporter;
use App\Tenancy\CampaignContact;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mime\Message;
use Throwable;

/**
 * Sends one blast to the people its rule selects.
 *
 * **One job per blast, not one per recipient (D-18).** A job per recipient
 * would put one row into the *central* `jobs` table for every person a campaign
 * writes to -- 225,000 payloads for one send of one campaign, in the one table
 * DEC-1 says must not accumulate a campaign's work -- and it buys nothing that
 * is not already had. Resumption is carried by `blast_recipients` (D-14), which
 * exists whichever shape this takes; and per-message failure isolation is had
 * inside a blast-level job by recording the failure on the recipient's own row
 * and carrying on, which is what happens below. A third shape was considered --
 * one job per chunk, re-dispatching itself -- and is not needed while the claim
 * below makes a duplicate delivery impossible rather than merely unlikely.
 * **Trigger to revisit:** the first send measured to exceed the queue's
 * visibility window in a way the claim does not already make safe.
 *
 * **A recipient is claimed before the message is handed over, never after.**
 * That is the whole of the at-most-once guarantee and it is the choice this
 * module cannot get wrong twice: a duplicate is in somebody's inbox and no
 * later commit recalls it, while an unsent recipient is a row that says so. The
 * cost is paid in the open -- a process killed between the claim and the send
 * leaves a row carrying neither a `sent_at` nor a reason, which is the true
 * statement that nobody knows whether it went.
 *
 * **The claim has to be the database's answer, because the queue hands a job
 * over again after `retry_after`, whether or not its worker is still going.**
 * That is 90 seconds unless a deployment says otherwise, and the lock below
 * runs out with it, so a send that outlasts it is taken by a second worker
 * *while the first is still running* -- by default, with nothing misconfigured.
 * That is one campaign, one blast, one dispatch and two senders, which no
 * dispatch-time lock addresses at all. The unique index on (blast_id,
 * supporter_id) is what holds; a claim that conflicts on exactly that pair
 * turns "has this person already had it?" into the write itself rather than a
 * read another worker can race.
 *
 * **The campaign goes in the lock key, never in the container (deferral 23,
 * L-27).** WithoutOverlapping resolves the container's cache repository, which
 * escapes the tenancy package's per-campaign tagging entirely -- measured three
 * separate times in this project, and tags never reach a lock name in any case.
 * A key built from a blast id alone would be one lock shared by every campaign,
 * because every campaign's ids restart at 1, and one campaign's send would be
 * silently turned away by another campaign's. The campaign id is carried as a
 * property rather than read from `tenant()` at middleware time, so the key does
 * not depend on which listener has run yet.
 *
 * **Copies leave no faster than the provider accepts them (D-71).** A copy
 * sent past the account's rate is dropped rather than delayed, and its refusal
 * is final by the claim's design, so SendPace spaces the handovers instead of
 * anything here retrying them. Why a pace and not a retry, and what it does not
 * cover, are recorded there.
 *
 * **This job carries identifiers, never rows.** A model property serializes as
 * a ModelIdentifier, so no supporter reaches the central payload; the campaign
 * id is a plain string and is written verbatim, which is exactly why it is a
 * campaign id and not anything about a person.
 *
 * **And every statement here binds keys and timestamps, never people** -- which
 * is a different answer from the importer's, and a better one. Phase 1 had to
 * guard two statements whose bindings were addresses, because a QueryException
 * inlines every binding into the SQL it prints. Nothing here does: the audience
 * query binds a status and either folded postcode prefixes or a district's ZIP
 * codes with the pattern that checks them -- a rule an operator wrote or ZIP
 * codes read from the shipped relation, never a value from a supporter's row --
 * and the claim and its resolution bind two integers, a timestamp and the id
 * the provider gave the copy, which the central key binds again beside the
 * campaign id -- an id, never an address, and the central write's refusal is
 * logged without it (D-89). The one
 * place an address exists in this file is the mail envelope, which is not a
 * database binding -- and the transport's *complaint* about it is scrubbed
 * below before it is stored.
 *
 * **The claim now also carries a credential back out, and both directions are
 * accounted for.** It binds no more than it did; what changed is that it
 * *returns* the token the message's link will hold, which goes into one
 * message and nowhere else. A unique violation would print such a token in the
 * database's own DETAIL, so that exception is rethrown below with the SQLSTATE
 * and nothing else, rather than reaching a log, a failed job, or the
 * `failure_reason` an operator reads.
 */
final class SendBlast implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * How many supporters are read at a time.
     *
     * Bounds the memory a list of any size costs. Measured at Step 3: chunking
     * 225,000 recipients 500 at a time costs 986 ms at flat memory, and the
     * per-recipient write rather than the audience query is what dominates a
     * real send -- until a sending rate is set, when the pace dominates both.
     */
    private const int CHUNK = 500;

    /**
     * How much of a transport's complaint is kept.
     *
     * Long enough for the useful half -- an SMTP response code and its reason --
     * and bounded because the column is text and there is one row per recipient.
     */
    private const int REASON_LIMIT = 500;

    /**
     * How long the lock lasts where the connection names no wait of its own.
     *
     * What Laravel's own database and Redis connectors assume when
     * `retry_after` is missing. `sync` never retries, so there it only has to be
     * above zero: a lock of zero seconds is one that never runs out.
     */
    private const int UNSTATED_RETRY_AFTER = 60;

    /**
     * Retried, and safe to retry only because of the claim.
     *
     * A transient fault part-way through a send should resume rather than
     * abandon a half-written blast, and resuming is exactly what re-entering
     * this job does: every recipient already claimed is skipped by the unique
     * index. Without that index this number would have to be 1, and a blast
     * that failed at 3,000 of 12,000 could only be given up on.
     *
     * **A try the lock turns away is still one of the three.** That is why the
     * lock in middleware() may not outlive the wait between them: one that did
     * would spend them all on being turned away, and a killed worker's blast
     * would fail with people still owed their copy.
     */
    public int $tries = 3;

    public function __construct(
        private readonly Blast $blast,
        private readonly string $campaignId,
    ) {}

    /**
     * Keep two workers from running one campaign's blast at the same time, for
     * as long as the queue itself would leave the first one alone.
     *
     * The unique index is what makes a duplicate delivery impossible; this is
     * what stops the second worker doing the work at all, rather than doing it
     * and being refused a row at a time.
     *
     * `expireAfter` is not optional. Without it the lock is held until the job
     * releases it, so a worker killed mid-send would leave a blast that no
     * later attempt could ever pick up -- a send stuck forever, by a mechanism
     * added to make sending safer.
     *
     * **And it lasts exactly the queue's own `retry_after` (D-139).** By the
     * time the job is handed over again, a killed worker's lock is running out
     * too, so the retry gets in and finishes. It can still be turned away once,
     * because the lock is taken a moment after the job is; `releaseAfter`
     * brings it back a minute later. The cost is that a send outlasting
     * `retry_after` gets a second sender beside it, which a worker's
     * `--timeout` below `retry_after` prevents, and which the claim keeps from
     * writing to anybody twice.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->campaignId.':blast:'.$this->blast->getKey()))
                ->releaseAfter(60)
                ->expireAfter($this->secondsUntilRetried()),
        ];
    }

    public function handle(SendPace $pace): void
    {
        $blast = $this->blast;

        if (! $blast->status->isCommitted()) {
            // Only reachable if something dispatched this around the controller,
            // which is the one place that moves a blast out of draft. Said in a
            // sentence rather than left to send a message the campaign never
            // committed -- and never by committing it here, because that would
            // put the irreversible decision in the thing that carries it out.
            throw new RuntimeException('This blast has not been committed to sending.');
        }

        $blast->forceFill([
            'status' => BlastStatus::Sending,
            'failure_reason' => null,
        ])->save();

        // Read once, outside the loop. Both are the campaign's own and neither
        // changes during a send; reading them per message would be a query per
        // recipient for a value that cannot move.
        $campaignName = trim((string) tenant('name'));
        $replyTo = CampaignContact::address();

        // **The audience is consumed here, never re-derived.** BlastAudience
        // returns a query precisely so that the count an operator was shown and
        // the set this walks come from the same lines of code. A second query
        // written here would be the defect that class exists to prevent.
        BlastAudience::for($blast)->chunkById(
            self::CHUNK,
            function ($supporters) use ($blast, $campaignName, $replyTo, $pace): void {
                foreach ($supporters as $supporter) {
                    $this->deliver($blast, $supporter, $campaignName, $replyTo, $pace);
                }
            }
        );

        $blast->forceFill([
            'status' => BlastStatus::Sent,
            'finished_at' => now(),
        ])->save();
    }

    /**
     * Record why the send stopped, where the operator who started it can read it.
     *
     * Written into the campaign's own row rather than left to central
     * `failed_jobs`, which carries no campaign column and which no campaign
     * surface reads. This hook still runs in campaign context -- measured for
     * the importer at Phase 1 Step 4; it is the JobFailed listener writing the
     * central row that runs after tenancy reverts, not this.
     *
     * Whatever went out stays gone. There is no unwinding a blast, which is why
     * Failed is a state of its own rather than a way back to draft, and why the
     * recipient rows are the answer to "who had already had it".
     */
    public function failed(Throwable $exception): void
    {
        $this->blast->forceFill([
            'status' => BlastStatus::Failed,
            'failure_reason' => Str::limit($exception->getMessage(), self::REASON_LIMIT),
            'finished_at' => now(),
        ])->save();
    }

    /**
     * How long the queue waits before it hands this job to another worker.
     *
     * Asked of the connection the job is running on, which is not always the
     * default one, and never answered with zero: see UNSTATED_RETRY_AFTER.
     */
    private function secondsUntilRetried(): int
    {
        $connection = $this->job?->getConnectionName() ?? config('queue.default');
        $retryAfter = (int) config("queue.connections.{$connection}.retry_after");

        return $retryAfter > 0 ? $retryAfter : self::UNSTATED_RETRY_AFTER;
    }

    /**
     * Give one supporter their copy, unless they have already had it.
     */
    private function deliver(Blast $blast, Supporter $supporter, string $campaignName, ?string $replyTo, SendPace $pace): void
    {
        $linkToken = $this->claim($blast, $supporter);

        if ($linkToken === null) {
            // Already reached, by an earlier attempt at this job or by another
            // worker running it right now. Skipped in silence: a duplicate claim
            // is the mechanism working rather than anything to report.
            return;
        }

        // Paced after the claim, so a supporter already reached costs no pause.
        // The price is a longer window between a claim and its handover, in
        // which a killed worker leaves a row with neither a `sent_at` nor a
        // reason -- for a copy that never went, so never a duplicate.
        $pace->awaitTurn();

        $failure = null;
        $sent = null;

        try {
            $sent = Mail::to($supporter->email)->send(new BlastMessage(
                $blast,
                $campaignName,
                $replyTo,
                $this->unsubscribeUrlFor($linkToken),
            ));
        } catch (Throwable $exception) {
            $failure = $this->withoutNamingAnybody($exception, $supporter->email);
        }

        $providerMessageId = $this->providerMessageIdOf($sent);

        // Resolved outside the try, so that a fault in *recording* the send
        // cannot be mistaken for a fault in the send. Writing the failure from
        // inside the catch would also let a message that went out be marked as
        // one that did not -- and the table's check constraint would refuse the
        // row rather than accept the contradiction, turning one bad record into
        // a failed send.
        $this->resolve($blast, $supporter, $failure, $providerMessageId);

        if ($providerMessageId !== null) {
            $this->keyCentrally($blast, $providerMessageId);
        }
    }

    /**
     * What the provider calls the copy it just accepted, if it said (D-86).
     *
     * **Read from the sent message rather than from the `MessageSent` event
     * (D-89).** Only blast copies are keyed: invitations and account mail go
     * through the same mailer and raise the same event, and a listener there
     * would give every password reset a central row that resolves to nothing.
     * Here the id is in the hands of the one caller that has a copy to put it
     * on.
     *
     * SES's transport stamps the id it was given on the original message as
     * `X-SES-Message-ID`, the value every notice about that message carries as
     * `mail.messageId` -- measured equal at Step 2 on the production path. A
     * mailer that stamps nothing (`array`, `log`) and a send that failed both
     * answer null, which is the true statement that no notice can name this
     * copy.
     */
    private function providerMessageIdOf(?SentMessage $sent): ?string
    {
        $original = $sent?->getOriginalMessage();

        // The transport stamps the header only on a Message, by the same test,
        // so anything rawer than that carries no id to read.
        $header = $original instanceof Message ? $original->getHeaders()->get('X-SES-Message-ID') : null;

        if ($header === null) {
            return null;
        }

        $providerMessageId = trim($header->getBodyAsString());

        return $providerMessageId === '' ? null : $providerMessageId;
    }

    /**
     * Tell the central database which campaign this provider id belongs to
     * (D-86), and never let failing to do so stop the send.
     *
     * **Two databases, no shared transaction.** The provider has already
     * accepted the copy by the time this runs, so nothing here can make the
     * send not have happened -- and failing the job over it would leave the
     * rest of the blast unsent for the sake of one copy's later notices. So a
     * refused write is caught, and what it costs is said where an operator's
     * logs can carry it (D-89): this copy's notices will match nothing, and the
     * copy stays *not known*.
     *
     * **The log line names the campaign and the blast, and nothing else.** Not
     * the id, which is a join key to an address in the provider's records and
     * in every notice (D-89 refused logging one for that reason), and not the
     * database's own words, which print the id in a unique violation's DETAIL.
     * What survives is the SQLSTATE, which is what anybody debugs from -- the
     * same shape claim() uses for the credential it can collide on.
     */
    private function keyCentrally(Blast $blast, string $providerMessageId): void
    {
        try {
            ProviderMessage::query()->forceCreate([
                'provider_message_id' => $providerMessageId,
                'tenant_id' => $this->campaignId,
            ]);
        } catch (QueryException $exception) {
            Log::warning(sprintf(
                'A sent copy could not be keyed centrally, so its provider notices will match nothing: campaign %s, blast %d (SQLSTATE %s).',
                $this->campaignId,
                $blast->getKey(),
                $exception->getCode(),
            ));
        }
    }

    /**
     * Where this one supporter goes to stop receiving mail.
     *
     * **The one value in a blast that differs per recipient, and the reason it
     * is built here rather than read from a column.** The token names this
     * copy of this message and is minted by the claim; the URL around it is
     * this campaign's hostname plus a route, neither of which belongs in the
     * database.
     *
     * **It is the message's token rather than the supporter's, and that is the
     * whole of attribution (D-46).** A per-supporter token is the same in every
     * message somebody was ever sent, so the request that unsubscribes them
     * cannot say which one prompted it, and no later commit can work out what
     * the request did not carry. Links already mailed keep working -- the
     * supporter's token still resolves, exactly as D-16 promised the person
     * holding it -- and the withdrawal they produce is recorded as
     * unattributed rather than credited to whichever blast happened to be
     * last.
     *
     * **The absolute host is the load-bearing part, and it is the thing most
     * likely to be wrong in exactly this context.** A queued job has no request
     * to take a root URL from, so `route()` would fall back to APP_URL -- the
     * *central* host, where campaign routes are deliberately unreachable, and
     * where this link would therefore 404 for every supporter who clicked it.
     * `CampaignHostTenancyBootstrapper` is what makes it right: it forces the
     * root onto the campaign's own hostname when tenancy initializes, which is
     * precisely the case its docblock was written for. That is asserted with
     * two campaigns rather than assumed, because a URL generator that captured
     * one campaign's host and served it to the next would send one campaign's
     * supporters to another campaign's site -- the L-21 family, with somebody
     * else's unsubscribe page at the end of it.
     *
     * Unsigned, deliberately: the token *is* the credential (D-16(a)), and a
     * signature over the platform-wide APP_KEY would add a second one that
     * separates campaigns only by the hostname inside it.
     */
    private function unsubscribeUrlFor(string $linkToken): string
    {
        return route('unsubscribe.show', ['token' => $linkToken]);
    }

    /**
     * Take this supporter's copy of this blast, and hand back what the link in
     * it will say -- or nothing at all, when somebody already has.
     *
     * `on conflict do nothing` rather than an insert in a try: PostgreSQL's
     * form neither raises nor aborts the surrounding transaction, where a
     * refused insert would do both -- and every test in the campaign suite runs
     * inside one, so a claim written the other way would take the whole test
     * with it.
     *
     * **The conflict is named rather than left open, and the difference is a
     * measured defect rather than a nicety.** `insertOrIgnore` compiles to a
     * bare `on conflict do nothing`, which swallows *every* unique violation,
     * not the claim's. With a second unique index on this table that is wrong
     * in the worst available direction: measured, a claim that was new except
     * for a colliding `link_token` returned 0 and was read as "already
     * claimed", leaving that supporter with no message *and no row* -- which
     * breaks the promise this table is built on, that an unsent recipient is a
     * row that says so. Naming `(blast_id, supporter_id)` keeps "already
     * claimed" meaning exactly that, and lets anything else be an error.
     *
     * **The token comes back from the write itself.** The column's default
     * mints it, and `returning` hands it back in the same statement, so no
     * second query and no model hook stands between the claim and the link --
     * which is also what keeps the claim a single statement that two workers
     * can race safely.
     *
     * **A collision is rethrown without the database's own words.** A unique
     * violation prints the colliding value in its DETAIL, and here that value
     * is a live credential for somebody else's message -- which would then be
     * written to the log on every attempt, and into this campaign's own
     * `failure_reason` where an operator reads it. That is the same door
     * Phase 1 shut on a QueryException's inlined bindings, and the reason D-49
     * refused a check constraint. What survives is the SQLSTATE, which is what
     * anybody actually debugs from. The job then fails rather than losing
     * somebody quietly, and a retry mints a fresh token for the row that was
     * never written.
     */
    private function claim(Blast $blast, Supporter $supporter): ?string
    {
        $now = now();

        try {
            $claimed = DB::table('blast_recipients')->insertOrIgnoreReturning([
                'blast_id' => $blast->getKey(),
                'supporter_id' => $supporter->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ], ['link_token'], ['blast_id', 'supporter_id']);
        } catch (UniqueConstraintViolationException $exception) {
            throw new RuntimeException(sprintf(
                'A recipient could not be claimed: the database refused the write (SQLSTATE %s).',
                $exception->getCode(),
            ));
        }

        $row = $claimed->first();

        return $row === null ? null : (string) $row->link_token;
    }

    /**
     * Say what became of one claimed message.
     */
    private function resolve(Blast $blast, Supporter $supporter, ?string $failure, ?string $providerMessageId): void
    {
        DB::table('blast_recipients')
            ->where('blast_id', $blast->getKey())
            ->where('supporter_id', $supporter->getKey())
            ->update($failure === null
                ? ['sent_at' => now(), 'provider_message_id' => $providerMessageId, 'updated_at' => now()]
                : ['failure_reason' => $failure, 'updated_at' => now()]);
    }

    /**
     * A transport's complaint, with the address it is complaining about removed.
     *
     * **A mail failure names the person it failed to reach**, and it names them
     * in the words of whatever refused the message: an SMTP server answering
     * `550 5.1.1 <someone@example.test>: user unknown` puts an address straight
     * into the reason. Stored as-is that would make `blast_recipients` hold the
     * one thing its schema was designed not to -- a copy of a supporter's
     * address, in a row an erasure nulls the key of but cannot clean the text
     * of, which is exactly how D-10 stops being true.
     *
     * This is the same door Phase 1 found in a QueryException's inlined
     * bindings, arriving from the other side: there the database named the
     * person, here the mail transport does.
     *
     * The address is replaced rather than the message discarded, because the
     * half that matters is *why* -- the row already names who, by key. What
     * survives is the class of the failure and the server's own words about it.
     */
    private function withoutNamingAnybody(Throwable $exception, string $email): string
    {
        $reason = str_ireplace($email, '[the address]', $exception->getMessage());

        return Str::limit(sprintf('%s: %s', class_basename($exception), $reason), self::REASON_LIMIT);
    }
}
