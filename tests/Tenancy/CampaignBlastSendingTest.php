<?php

declare(strict_types=1);

use App\Blasts\BlastStatus;
use App\Blasts\SendBlast;
use App\Blasts\SendPace;
use App\Districts\ZctaDistricts;
use App\Models\Blast;
use App\Models\ProviderMessage;
use App\Models\Segment;
use App\Models\Supporter;
use App\Models\Tenant;
use App\Models\User;
use App\Supporters\SubscriptionStatus;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Symfony\Component\Mime\Email;
use Tests\Support\QueueWorker;

/**
 * What a send actually does, driven through a real worker.
 *
 * The campaign suite covers who may commit a blast and what the commit writes.
 * This file covers the part that cannot be seen from one request in one
 * campaign: that a send reaches only its own campaign's people, signs itself as
 * that campaign, is answerable to that campaign, cannot write to anybody twice
 * however many workers take the job, and hands copies to the mailer no faster
 * than the provider's rate, however many campaigns' blasts one worker runs.
 *
 * **Two campaigns throughout, never one (L-21).** A worker is the canonical
 * multi-campaign process -- it takes successive jobs for different campaigns in
 * one long-lived process that never restarts -- and every value a send touches
 * is one this project has already watched get captured once and served to
 * everybody: the database connection, the mail sender, the cached mailer, the
 * lock name. With a single campaign, "the first" and "the only" are the same
 * campaign and all of those pass.
 *
 * **The worker rather than a call to handle(), for the reason
 * Tests\Support\QueueWorker records**: a job's campaign is restored by a
 * listener on the JobProcessing event that only the worker raises, so calling
 * handle() directly would prove nothing about propagation, because the campaign
 * would still be whichever one the test left active.
 */
beforeEach(function (): void {
    // Rebuild the central schema without a wrapping transaction (see the Tenancy
    // suite note in tests/Pest.php — CREATE DATABASE cannot run in a transaction).
    Artisan::call('migrate:fresh');

    Artisan::call('campaign:create', [
        'name' => 'Harbor Cleanup',
        'domain' => 'harbor-cleanup.test',
        '--contact' => 'crew@harbor-cleanup.test',
    ]);
    Artisan::call('campaign:create', [
        'name' => 'Ridge Restoration',
        'domain' => 'ridge-restoration.test',
        '--contact' => 'trail@ridge-restoration.test',
    ]);

    config(['queue.default' => 'database']);
});

afterEach(function (): void {
    // Put back a relation deployDistrictRelation() stood aside, whether or not
    // the test that moved it passed.
    $shipped = resource_path(ZctaDistricts::fileFor(ZctaDistricts::SHIPPED_CONGRESS));

    if (file_exists($shipped.'.shipped')) {
        rename($shipped.'.shipped', $shipped);
    }

    tenancy()->end();

    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/**
 * Every message that really left, as the Symfony mail it was built into.
 *
 * Collected from the framework's own MessageSent event rather than from the
 * array transport's buffer, and that is not a preference. The mail bootstrapper
 * forgets every resolved mailer when tenancy reverts, which takes the transport
 * -- and its buffer -- with it, so a test reading the buffer after a worker had
 * finished would find an empty one and could not tell that from nothing having
 * been sent.
 *
 * **Returns an ArrayObject rather than an array, and that is not a style
 * choice.** PHP copies an array on return, so a helper that returned `$sent`
 * would hand the test an empty snapshot taken before the worker ran, and every
 * assertion about what was sent would read zero -- which is exactly how this
 * was first written and what nine failing tests reported. An object is shared
 * by handle, so what the listener appends is what the caller sees.
 *
 * @return ArrayObject<int, Email>
 */
function messagesSent(): ArrayObject
{
    /** @var ArrayObject<int, Email> $sent */
    $sent = new ArrayObject;

    Event::listen(MessageSent::class, function (MessageSent $event) use ($sent): void {
        $original = $event->sent->getOriginalMessage();

        if ($original instanceof Email) {
            $sent->append($original);
        }
    });

    return $sent;
}

/**
 * Give the active campaign some subscribed supporters and a committed blast.
 *
 * The blast arrives already queued, because committing is the campaign suite's
 * subject and handle() refuses a blast that is still a draft -- a send must not
 * be able to commit the blast it is carrying out.
 *
 * @param  list<string>  $addresses
 */
function committedBlastFor(array $addresses, string $subject = 'Save the harbor'): Blast
{
    foreach ($addresses as $address) {
        Supporter::factory()->create([
            'email' => $address,
            'subscription_status' => SubscriptionStatus::Subscribed,
        ]);
    }

    return Blast::factory()->queued()->create([
        'subject' => $subject,
        'body' => 'Come to the meeting on Thursday.',
    ]);
}

/**
 * The campaign as a job would find it.
 */
function sendingCampaign(string $slug): Tenant
{
    return Tenant::query()->where('slug', $slug)->firstOrFail();
}

test('a send reaches only its own campaign, and signs and answers as that campaign', function (): void {
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');
    $ridge = sendingCampaign('ridge-restoration');

    tenancy()->initialize($harbor);
    $harborBlast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test'], 'Harbor meeting');
    SendBlast::dispatch($harborBlast, (string) $harbor->getKey());

    tenancy()->initialize($ridge);
    $ridgeBlast = committedBlastFor(['cai@ridge.test'], 'Ridge meeting');
    SendBlast::dispatch($ridgeBlast, (string) $ridge->getKey());

    // Both jobs are queued, not run. Ending tenancy is what makes this a real
    // test of propagation rather than of a connection that happened to still be
    // open: the worker below starts from central context, exactly as a separate
    // worker process would.
    tenancy()->end();

    QueueWorker::runNextJobs(2);

    expect($sent)->toHaveCount(3);

    $byRecipient = [];

    foreach ($sent as $message) {
        $byRecipient[$message->getTo()[0]->getAddress()] = $message;
    }

    expect(array_keys($byRecipient))->toEqualCanonicalizing([
        'ama@harbor.test', 'bo@harbor.test', 'cai@ridge.test',
    ]);

    // Each campaign's own name on the envelope, its own reply address, and its
    // own subject. Stated as one assertion per campaign *and* as a disagreement,
    // because "Harbor Cleanup signs as Harbor Cleanup" is satisfied by a process
    // in which nothing had been captured yet -- it is the second campaign
    // reading differently that catches a value served to everybody.
    $harborMessage = $byRecipient['ama@harbor.test'];
    $ridgeMessage = $byRecipient['cai@ridge.test'];

    expect($harborMessage->getFrom()[0]->getName())->toBe('Harbor Cleanup')
        ->and($ridgeMessage->getFrom()[0]->getName())->toBe('Ridge Restoration')
        ->and($harborMessage->getFrom()[0]->getName())->not->toBe($ridgeMessage->getFrom()[0]->getName())
        ->and($harborMessage->getReplyTo()[0]->getAddress())->toBe('crew@harbor-cleanup.test')
        ->and($ridgeMessage->getReplyTo()[0]->getAddress())->toBe('trail@ridge-restoration.test')
        ->and($harborMessage->getSubject())->toBe('Harbor meeting')
        ->and($ridgeMessage->getSubject())->toBe('Ridge meeting');

    // The from *address* is the platform's for both, which is D-15's other half:
    // sending as the campaign's own domain needs SPF and DKIM alignment and a
    // verified domain, so the reply path carries the campaign and the envelope
    // does not (deferral 18, unfired).
    expect($harborMessage->getFrom()[0]->getAddress())
        ->toBe($ridgeMessage->getFrom()[0]->getAddress())
        ->toBe((string) config('mail.from.address'));

    // And each campaign's record names only its own people.
    tenancy()->initialize($harbor);
    expect(DB::table('blast_recipients')->count())->toBe(2)
        ->and(Blast::query()->whereKey($harborBlast->getKey())->sole()->status)->toBe(BlastStatus::Sent);

    tenancy()->initialize($ridge);
    expect(DB::table('blast_recipients')->count())->toBe(1)
        ->and(Blast::query()->whereKey($ridgeBlast->getKey())->sole()->status)->toBe(BlastStatus::Sent);
});

test('the message carries the campaign as its letterhead, never the platform', function (): void {
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    $body = $sent[0]->getTextBody();

    // Deferral 21, answered by construction rather than by steering
    // `config('app.name')`: this is the module's own Mailable with its own
    // template, so the platform's name never enters the body. Steering the key
    // instead would also have renamed the browser title on every campaign page
    // and the name in the split auth layout, because all three read it.
    expect($body)->toContain('Come to the meeting on Thursday.')
        ->and($body)->toContain('Harbor Cleanup')
        ->and($body)->toContain('crew@harbor-cleanup.test')
        ->and($body)->not->toContain((string) config('app.name'));

    // The platform's name really is different from the campaign's, so the
    // assertion above is not satisfied by the two being the same string.
    expect(config('app.name'))->not->toBe('Harbor Cleanup');
});

test('a campaign with no reply address sends without one rather than answering to the platform', function (): void {
    $sent = messagesSent();

    Artisan::call('campaign:create', ['name' => 'Quiet Coalition']);
    $quiet = sendingCampaign('quiet-coalition');

    tenancy()->initialize($quiet);
    $blast = committedBlastFor(['dee@quiet.test']);
    SendBlast::dispatch($blast, (string) $quiet->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    // No reply path at all. Falling back to the platform's address would route
    // a supporter's answer to people who cannot act on it and never asked to
    // receive it, which is worse than a message that cannot be answered.
    expect($sent[0]->getReplyTo())->toBe([])
        ->and($sent[0]->getTextBody())->toContain('not monitored');
});

test('running the same send twice writes to nobody twice', function (): void {
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test']);

    // Dispatched twice on purpose. This is not a double-click -- the controller
    // makes that impossible -- it is the state `retry_after` produces by
    // default: a send longer than 90 seconds is released back to the queue and
    // a second worker takes it while the first is still running.
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJobs(2);

    // Two people, two messages, from two runs of the same send. The claim is an
    // insert against a unique index, so the second run finds every recipient
    // already taken and sends nothing.
    expect($sent)->toHaveCount(2);

    tenancy()->initialize($harbor);

    expect(DB::table('blast_recipients')->count())->toBe(2)
        ->and(DB::table('blast_recipients')->whereNotNull('sent_at')->count())->toBe(2);
});

test('a send that stops part-way resumes rather than starting again', function (): void {
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test', 'cai@harbor.test']);

    // One supporter was already reached before the send died -- exactly the row
    // a killed worker leaves behind. Written directly, because the only other
    // way to produce it is to kill a process mid-job.
    $alreadyReached = Supporter::query()->where('email', 'ama@harbor.test')->sole();

    DB::table('blast_recipients')->insert([
        'blast_id' => $blast->getKey(),
        'supporter_id' => $alreadyReached->getKey(),
        'sent_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    // Two messages, not three. **This is the whole reason blast_recipients
    // exists** (D-14): without it the only options are abandoning the send or
    // restarting it from the top, and restarting writes to everybody already
    // reached a second time.
    expect($sent)->toHaveCount(2)
        ->and(array_map(fn (Email $m): string => $m->getTo()[0]->getAddress(), $sent->getArrayCopy()))
        ->toEqualCanonicalizing(['bo@harbor.test', 'cai@harbor.test']);

    tenancy()->initialize($harbor);
    expect(DB::table('blast_recipients')->count())->toBe(3);
});

test('an unsubscribed supporter is left out even though the blast was written before they left', function (): void {
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test']);

    // Somebody who asked not to be contacted after the blast was composed and
    // committed. D-14's whole reason for storing a rule rather than a list: a
    // recipient list frozen at compose time would mail them anyway, which is the
    // one outcome bulk email must never produce.
    Supporter::factory()->create([
        'email' => 'gone@harbor.test',
        'subscription_status' => SubscriptionStatus::Unsubscribed,
    ]);

    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getTo()[0]->getAddress())->toBe('ama@harbor.test');

    tenancy()->initialize($harbor);
    expect(DB::table('blast_recipients')->count())->toBe(1);
});

test('one refused address fails that message and not the send', function (): void {
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);

    // An address the mail transport will refuse. It stands for any complaint a
    // transport makes about one recipient -- an SMTP `550 5.1.1 <address>: user
    // unknown` is the same shape -- and it is the cheapest one to produce
    // without a provider.
    $blast = committedBlastFor(['ama@harbor.test', 'not a real address', 'cai@harbor.test']);

    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    // The other two still went. One bad row in a list of thousands is ordinary,
    // and abandoning the send over it would be far worse than skipping it.
    expect($sent)->toHaveCount(2);

    tenancy()->initialize($harbor);

    $refused = DB::table('blast_recipients')->whereNotNull('failure_reason')->sole();

    expect(DB::table('blast_recipients')->count())->toBe(3)
        ->and(DB::table('blast_recipients')->whereNotNull('sent_at')->count())->toBe(2)
        // **The address is not in the reason**, which is the same door Phase 1
        // found in a QueryException's inlined bindings, arriving from the other
        // side: there the database named the person, here the mail transport
        // does. Stored as given it would make this table hold a copy of an
        // address that an erasure nulls the key of but cannot clean the text of.
        ->and($refused->failure_reason)->not->toContain('not a real address')
        ->and($refused->failure_reason)->toContain('[the address]')
        // And it still says what went wrong, so this is not satisfied by a
        // reason that says nothing at all.
        ->and($refused->failure_reason)->toContain('addr-spec');

    // The send as a whole finished. A per-recipient failure is not a failed
    // blast, which is why the two carry separate reasons.
    expect(Blast::query()->whereKey($blast->getKey())->sole()->status)->toBe(BlastStatus::Sent);
});

test('the queued payload names no supporter, and central holds no campaign mail', function (): void {
    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['very.private.person@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    $central = (string) config('tenancy.database.central_connection');
    $payload = (string) DB::connection($central)->table('jobs')->sole()->payload;

    // The job carries identifiers, never rows: a model property serializes as a
    // ModelIdentifier, while a plain string is written verbatim -- which is
    // exactly why the one plain string it carries is a campaign id.
    expect($payload)->not->toContain('very.private.person@harbor.test')
        ->and($payload)->toContain((string) $harbor->getKey())
        // Read out of the decoded payload rather than matched in the raw JSON,
        // where every backslash in the class name is escaped.
        ->and(json_decode($payload, true)['displayName'])->toBe(SendBlast::class)
        ->and(json_decode($payload, true)['data']['command'])->toContain('ModelIdentifier');
});

test('the send declares campaign-scoped overlap protection that a crashed worker cannot leave held', function (): void {
    $harbor = sendingCampaign('harbor-cleanup');
    $ridge = sendingCampaign('ridge-restoration');

    tenancy()->initialize($harbor);
    $harborBlast = committedBlastFor(['ama@harbor.test']);

    tenancy()->initialize($ridge);
    $ridgeBlast = committedBlastFor(['cai@ridge.test']);
    tenancy()->end();

    // **The configuration invariant behind the two behavioural tests below, and
    // it is not decoration.** Removing the middleware altogether makes those two
    // error inside their own helper -- `middleware()[0]` on an empty array --
    // rather than fail for the reason they name, which is a break red for the
    // wrong reason. This is the assertion that reports the removal itself.
    $harborJob = new SendBlast($harborBlast, (string) $harbor->getKey());
    $ridgeJob = new SendBlast($ridgeBlast, (string) $ridge->getKey());

    expect($harborJob->middleware())->toHaveCount(1)
        ->and($harborJob->middleware()[0])->toBeInstanceOf(WithoutOverlapping::class);

    $harborKey = $harborJob->middleware()[0]->getLockKey($harborJob);
    $ridgeKey = $ridgeJob->middleware()[0]->getLockKey($ridgeJob);

    // Blast ids restart at 1 in every campaign, so without the campaign in the
    // key these two strings would be identical -- one lock shared by every
    // campaign on the platform (L-27).
    expect($harborBlast->getKey())->toBe($ridgeBlast->getKey())
        ->and($harborKey)->not->toBe($ridgeKey)
        ->and($harborKey)->toContain((string) $harbor->getKey())
        ->and($ridgeKey)->toContain((string) $ridge->getKey());

    // And the lock expires. Without this a worker killed mid-send leaves the
    // lock held forever, and the blast can never be picked up again -- a send
    // stuck permanently by the mechanism added to make sending safer.
    expect($harborJob->middleware()[0]->expiresAfter)->toBeGreaterThan(0);
});

test('two campaigns do not share one send lock', function (): void {
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');
    $ridge = sendingCampaign('ridge-restoration');

    tenancy()->initialize($harbor);
    $harborBlast = committedBlastFor(['ama@harbor.test']);

    tenancy()->initialize($ridge);
    $ridgeBlast = committedBlastFor(['cai@ridge.test']);
    SendBlast::dispatch($ridgeBlast, (string) $ridge->getKey());
    tenancy()->end();

    // **L-27's measured harm, set up deliberately.** Blast ids restart at 1 in
    // every campaign, so these two blasts have the same id -- and cache locks
    // are not campaign-scoped even where the cache around them is, because the
    // container's cache alias escapes the tenancy wrapper's `__call` tagging and
    // a tag never reaches a lock name anyway. A key built from the blast id
    // alone would therefore be one lock shared by both campaigns.
    expect($harborBlast->getKey())->toBe($ridgeBlast->getKey());

    $harborLock = holdSendLock($harborBlast, $harbor);

    expect($harborLock->get())->toBeTrue();

    QueueWorker::runNextJob();

    // Ridge's send ran while Harbor's lock was held. With the campaign out of
    // the key it would have been released instead -- one campaign's blast
    // silently turned away by another campaign's, with no failure raised and no
    // row written.
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getTo()[0]->getAddress())->toBe('cai@ridge.test');

    $harborLock->release();
});

test('one campaign cannot run its own send twice at once', function (): void {
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    // The positive beside the negative above, on the same mechanism (L-19).
    // "Ridge ran while Harbor's lock was held" is satisfied by a lock that never
    // holds anything at all, so this asserts the lock does stop the send it is
    // meant to stop.
    $held = holdSendLock($blast, $harbor);

    expect($held->get())->toBeTrue();

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(0);

    tenancy()->initialize($harbor);
    expect(DB::table('blast_recipients')->count())->toBe(0);

    $held->release();
});

/**
 * Hold the lock a send for this blast in this campaign would take.
 *
 * **The key is asked of the middleware itself** rather than spelled out here,
 * so it cannot drift from the key the job actually uses -- a test hard-coding
 * the string would keep passing against a job whose key had changed shape,
 * which is the one thing the two tests above exist to notice.
 *
 * **And the lock is taken from the container's cache repository rather than
 * through the Cache facade, which is L-27 arriving in the test harness.**
 * WithoutOverlapping resolves `Illuminate\Contracts\Cache\Repository`; the
 * facade resolves the cache *manager*, which the tenancy package wraps. Under an
 * array store those are two different store objects holding two different lock
 * tables, so a lock taken through the facade is invisible to the middleware --
 * measured, after a lock that should have blocked a send did not.
 */
function holdSendLock(Blast $blast, Tenant $campaign): Lock
{
    $job = new SendBlast($blast, (string) $campaign->getKey());

    return app(CacheRepository::class)->lock($job->middleware()[0]->getLockKey($job), 60);
}

/*
 * A worker killed partway through a send (D-139).
 *
 * The queue hands a job over again `retry_after` seconds after it was taken,
 * and a try the lock turns away is still one of the job's three. A lock that
 * outlives that wait therefore spends every try on being turned away, and the
 * message fails with people still owed their copy.
 *
 * The kill is planted, never performed: the job reserved as a worker reserves
 * it, its lock taken, some copies claimed, and nothing released. Those rows and
 * that lock are all a killed process leaves behind.
 */

/**
 * Leave a send exactly as a worker killed partway through it would.
 *
 * Takes the next waiting job for good, so the queue sees it reserved by nobody
 * who will ever finish it. `$lockedAfter` is how many seconds passed between
 * the reservation and the lock: a worker takes them in that order, and the
 * lock's life starts at the second.
 *
 * @param  list<string>  $reached  who had been handed their copy
 * @param  string|null  $unresolved  who was claimed and never heard of again
 */
function killWorkerPartway(Blast $blast, Tenant $campaign, array $reached, int $lockedAfter = 0, ?string $unresolved = null): void
{
    expect(app('queue')->connection('database')->pop('default'))->not->toBeNull('no job was waiting to be taken');

    test()->travel($lockedAfter)->seconds();

    // Asked of the middleware for its key and its length alike, so this is the
    // lock the job would really have held.
    $job = new SendBlast($blast, (string) $campaign->getKey());
    $lock = $job->middleware()[0];

    expect(app(CacheRepository::class)->lock($lock->getLockKey($job), $lock->expiresAfter)->get())
        ->toBeTrue('the worker about to be killed could not take the lock, so it never sent anything');

    $campaign->run(function () use ($blast, $reached, $unresolved): void {
        foreach (array_filter([...$reached, $unresolved]) as $address) {
            DB::table('blast_recipients')->insert([
                'blast_id' => $blast->getKey(),
                'supporter_id' => Supporter::query()->where('email', $address)->sole()->getKey(),
                'sent_at' => $address === $unresolved ? null : now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Blast::query()->whereKey($blast->getKey())->update(['status' => BlastStatus::Sending]);
    });
}

/**
 * Let the queue retry until it has nothing left to try, a minute apart.
 *
 * A minute because that is how long a try turned away by the lock waits. Stops
 * once the job is gone, whether it finished or failed: which of the two is the
 * caller's question.
 */
function runEveryRetryLeft(): void
{
    $jobs = DB::connection((string) config('tenancy.database.central_connection'))->table('jobs');

    for ($tries = 0; $tries < 3 && $jobs->clone()->exists(); $tries++) {
        QueueWorker::runNextJob();

        test()->travel(61)->seconds();
    }
}

/**
 * Who the messages collected so far went to, one entry per message.
 *
 * @param  ArrayObject<int, Email>  $sent
 * @return list<string>
 */
function addressesWrittenTo(ArrayObject $sent): array
{
    return array_values(array_map(
        fn (Email $message): string => $message->getTo()[0]->getAddress(),
        $sent->getArrayCopy(),
    ));
}

test('a message whose worker was killed resumes, and everybody still owed a copy gets one', function (): void {
    config(['queue.connections.database.retry_after' => 1954]);
    $this->freezeSecond();

    $sent = messagesSent();
    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test', 'cai@harbor.test', 'dee@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    killWorkerPartway($blast, $harbor, reached: ['ama@harbor.test'], unresolved: 'bo@harbor.test');

    $this->travel(1955)->seconds();
    runEveryRetryLeft();

    tenancy()->initialize($harbor);

    expect($blast->fresh()->status)->toBe(BlastStatus::Sent)
        // Exactly the two still owed one. Not Ama, who has it, and not Bo:
        // nobody can know whether a copy claimed and never resolved went out,
        // and a second one could not be recalled.
        ->and(addressesWrittenTo($sent))->toEqualCanonicalizing(['cai@harbor.test', 'dee@harbor.test'])
        ->and(DB::table('blast_recipients')->count())->toBe(4);

    $unresolved = DB::table('blast_recipients')->whereNull('sent_at')->sole();

    // And Bo's row still says neither, rather than being tidied into an answer.
    expect($unresolved->supporter_id)->toBe(Supporter::query()->where('email', 'bo@harbor.test')->sole()->getKey())
        ->and($unresolved->failure_reason)->toBeNull();
});

test('a retry that arrives just before the lock runs out is turned away once and then finishes', function (): void {
    config(['queue.connections.database.retry_after' => 1954]);
    $this->freezeSecond();

    $sent = messagesSent();
    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test', 'cai@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    killWorkerPartway($blast, $harbor, reached: ['ama@harbor.test'], lockedAfter: 2);

    // 1,955 seconds after the job was taken and 1,953 after the lock was: the
    // queue already offers the job and the lock still has a second to run.
    $this->travel(1953)->seconds();
    QueueWorker::runNextJob();

    expect(addressesWrittenTo($sent))->toBe([]);

    $this->travel(61)->seconds();
    runEveryRetryLeft();

    tenancy()->initialize($harbor);

    expect($blast->fresh()->status)->toBe(BlastStatus::Sent)
        ->and(addressesWrittenTo($sent))->toEqualCanonicalizing(['bo@harbor.test', 'cai@harbor.test']);
});

test('a message whose worker was killed twice finishes at the third attempt', function (): void {
    config(['queue.connections.database.retry_after' => 1954]);
    $this->freezeSecond();

    $sent = messagesSent();
    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test', 'cai@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    killWorkerPartway($blast, $harbor, reached: ['ama@harbor.test']);
    $this->travel(1955)->seconds();

    killWorkerPartway($blast, $harbor, reached: ['bo@harbor.test']);
    $this->travel(1955)->seconds();

    // One run and no more: this is the last of the job's three tries.
    QueueWorker::runNextJob();

    tenancy()->initialize($harbor);

    expect($blast->fresh()->status)->toBe(BlastStatus::Sent)
        ->and(addressesWrittenTo($sent))->toBe(['cai@harbor.test'])
        ->and(DB::table('blast_recipients')->whereNotNull('sent_at')->count())->toBe(3);
});

test('one campaign\'s killed send neither holds up nor touches another campaign\'s message of the same id', function (): void {
    config(['queue.connections.database.retry_after' => 1954]);
    $this->freezeSecond();

    $sent = messagesSent();
    $harbor = sendingCampaign('harbor-cleanup');
    $ridge = sendingCampaign('ridge-restoration');

    tenancy()->initialize($harbor);
    $harborBlast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test']);
    SendBlast::dispatch($harborBlast, (string) $harbor->getKey());

    tenancy()->initialize($ridge);
    $ridgeBlast = committedBlastFor(['cai@ridge.test', 'dee@ridge.test']);
    SendBlast::dispatch($ridgeBlast, (string) $ridge->getKey());
    tenancy()->end();

    expect($harborBlast->getKey())->toBe($ridgeBlast->getKey());

    killWorkerPartway($harborBlast, $harbor, reached: ['ama@harbor.test']);

    // At once, with Harbor's lock left held by a worker that no longer exists.
    QueueWorker::runNextJob();

    expect(addressesWrittenTo($sent))->toEqualCanonicalizing(['cai@ridge.test', 'dee@ridge.test']);

    $this->travel(1955)->seconds();
    runEveryRetryLeft();

    // Harbor's resumes for the one person it still owed, and Ridge's people
    // hear nothing more.
    expect(addressesWrittenTo($sent))->toEqualCanonicalizing(['cai@ridge.test', 'dee@ridge.test', 'bo@harbor.test'])
        ->and($harbor->run(fn () => $harborBlast->fresh()->status))->toBe(BlastStatus::Sent)
        ->and($ridge->run(fn () => $ridgeBlast->fresh()->status))->toBe(BlastStatus::Sent);
});

test('a second worker that takes over a send still running writes to nobody twice', function (): void {
    // The cost of a lock that lasts only `retry_after`: a send that outlasts it
    // is picked up by a second worker while the first is still going. Deployed,
    // the worker's own timeout ends a send before that. Here it is made to
    // happen, because the claim has to hold when it does.
    config(['queue.connections.database.retry_after' => 90]);
    $this->freezeSecond();

    $sent = messagesSent();
    $harbor = sendingCampaign('harbor-cleanup');
    $everybody = ['ama@harbor.test', 'bo@harbor.test', 'cai@harbor.test', 'dee@harbor.test', 'eli@harbor.test'];

    tenancy()->initialize($harbor);
    $blast = committedBlastFor($everybody);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    $bySecondWorker = null;

    Event::listen(MessageSent::class, function () use ($sent, $harbor, &$bySecondWorker): void {
        // Once, at the first worker's second copy: handed over, and not yet
        // recorded as sent.
        if ($bySecondWorker !== null || count($sent) !== 2) {
            return;
        }

        $bySecondWorker = 0;
        $this->travel(91)->seconds();

        tenancy()->end();
        QueueWorker::runNextJob();
        tenancy()->initialize($harbor);

        $bySecondWorker = count($sent) - 2;
    });

    QueueWorker::runNextJob();

    tenancy()->initialize($harbor);

    // The second worker really did send, so "nobody twice" below is a claim
    // that held rather than a second worker that never got in.
    expect($bySecondWorker)->toBe(3)
        ->and(addressesWrittenTo($sent))->toEqualCanonicalizing($everybody)
        ->and($blast->fresh()->status)->toBe(BlastStatus::Sent)
        ->and(DB::table('blast_recipients')->whereNotNull('sent_at')->count())->toBe(5);
});

test('the send lock lasts as long as the connection running the job waits before retrying it', function (): void {
    config([
        'queue.connections.database.retry_after' => 1954,
        'queue.connections.another' => ['retry_after' => 777],
    ]);

    $lockedFor = function (?string $connection): int {
        $job = new SendBlast(new Blast, 'a-campaign');

        if ($connection !== null) {
            $job->setJob(new SyncJob(app(), '{}', $connection, 'default'));
        }

        return $job->middleware()[0]->expiresAfter;
    };

    // The running connection's own, not whichever one is the default.
    expect($lockedFor('database'))->toBe(1954)
        ->and($lockedFor('another'))->toBe(777)
        ->and($lockedFor(null))->toBe(1954);
});

test('the send lock always runs out, whatever the connection says about retrying', function (array $connection): void {
    config(['queue.connections.another' => $connection]);

    $job = new SendBlast(new Blast, 'a-campaign');
    $job->setJob(new SyncJob(app(), '{}', 'another', 'default'));

    // Zero is a lock that never expires, so a killed worker would leave a
    // message that no later attempt could ever pick up.
    expect($job->middleware()[0]->expiresAfter)->toBeGreaterThan(0);
})->with([
    'no value, as `sync` has none' => [['driver' => 'sync']],
    'null' => [['retry_after' => null]],
    'zero' => [['retry_after' => 0]],
]);

/*
 * The way out, in the message (D-16).
 *
 * Step 4 shipped a module that could mail a campaign's whole list and offered
 * nobody a way off it, and marked the gap in the template itself. These are
 * what close it, and the last of them is the only test in this project that
 * follows the whole path a real supporter walks: a send, the message it
 * produced, the link inside it, and the row it changes.
 */

test('every message carries a way off the list, and no two carry the same one', function (): void {
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test']);
    $supporterTokens = Supporter::query()->pluck('unsubscribe_token', 'email');
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(2);

    tenancy()->initialize($harbor);
    $linkTokens = DB::table('blast_recipients')
        ->join('supporters', 'supporters.id', '=', 'blast_recipients.supporter_id')
        ->where('blast_recipients.blast_id', $blast->getKey())
        ->pluck('blast_recipients.link_token', 'supporters.email');
    tenancy()->end();

    foreach ($sent as $message) {
        $address = $message->getTo()[0]->getAddress();

        // **The one value that differs between two recipients' copies, and it
        // now names the copy rather than the reader (D-46).** A per-supporter
        // token is identical in every message that person was ever sent, so
        // the request it produces cannot say which message prompted it. This
        // one is minted by the claim, so each copy of each blast carries its
        // own.
        expect($message->getTextBody())->toContain('/unsubscribe/'.$linkTokens[$address])
            // And the supporter's own token is *not* in the message, which is
            // what makes the assertion above a change rather than an addition
            // -- both are uuids on this campaign's rows, so a message carrying
            // both would satisfy the first assertion while attributing
            // nothing.
            ->and($message->getTextBody())->not->toContain((string) $supporterTokens[$address]);
    }

    // And they really are different links, so the assertion above is not
    // satisfied by one token shared between two people -- which is the schema
    // defect the unique index exists to refuse and which would look exactly
    // like a working send from here.
    expect($linkTokens['ama@harbor.test'])->not->toBe($linkTokens['bo@harbor.test']);
});

test('a refused claim says the SQLSTATE and never the credential it collided on', function (): void {
    // **The second unique index changes what a refused claim means, and the
    // message it would print.** `insertOrIgnore` compiles to a bare `on
    // conflict do nothing`, which swallows every unique violation: measured, a
    // claim colliding only on `link_token` came back as "already claimed",
    // leaving that supporter with no message and no row at all. Naming the
    // pair instead lets a token collision raise -- and a unique violation
    // prints the colliding value in its DETAIL, which here is a live
    // credential for somebody else's copy, on its way to the log, the failed
    // job and the `failure_reason` an operator reads.
    //
    // **The collision is forced by pinning the column's default**, because two
    // random uuids do not collide and a guard that waited for one would never
    // run. **handle() directly rather than the worker**, deliberately: the
    // claim is what is under test, and a worker would retry the failure three
    // times and bury the message this asserts inside failed_jobs.
    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);

    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test']);
    $pinned = '11111111-2222-4333-8444-555555555555';

    // Inlined rather than bound: PostgreSQL cannot infer a parameter's type in
    // a DDL default and answers 42P18. The value is this file's own constant.
    DB::statement('alter table "blast_recipients" alter column "link_token" set default \''.$pinned.'\'::uuid');

    $thrown = null;

    try {
        (new SendBlast($blast, (string) $harbor->getKey()))->handle(app(SendPace::class));
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown->getMessage())->toContain('SQLSTATE 23505')
        // The whole point: the database's own words carried the token, and
        // these do not.
        ->and($thrown->getMessage())->not->toContain($pinned)
        // Nor is the original attached, which would put its message straight
        // back into whatever records this one (the importer's rule).
        ->and($thrown->getPrevious())->toBeNull();

    // One supporter was claimed and one was not, and the one that was not has
    // no row -- which is the state the job now fails loudly on instead of
    // treating as somebody who had already been written to.
    expect(DB::table('blast_recipients')->count())->toBe(1)
        ->and(DB::table('blast_recipients')->value('link_token'))->toBe($pinned);

    tenancy()->end();
});

test('a second blast to the same person carries a different link from the first', function (): void {
    // **The property that makes attribution possible at all**, and the one a
    // per-supporter token cannot have: the same reader, two messages, two
    // links. Without it "which message prompted this?" has no answer in the
    // request, which is where D-46 found attribution missing.
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $first = committedBlastFor(['ama@harbor.test'], 'First meeting');
    SendBlast::dispatch($first, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    tenancy()->initialize($harbor);
    $second = Blast::factory()->queued()->create(['subject' => 'Second meeting', 'body' => 'Another Thursday.']);
    SendBlast::dispatch($second, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(2);

    tenancy()->initialize($harbor);
    $tokens = DB::table('blast_recipients')->orderBy('blast_id')->pluck('link_token', 'blast_id');
    tenancy()->end();

    expect($tokens)->toHaveCount(2)
        ->and($tokens[$first->getKey()])->not->toBe($tokens[$second->getKey()])
        // Each blast's own token is in its own message and in no other, read
        // out of what was mailed rather than rebuilt from the rows.
        ->and($sent[0]->getTextBody())->toContain('/unsubscribe/'.$tokens[$first->getKey()])
        ->and($sent[0]->getTextBody())->not->toContain((string) $tokens[$second->getKey()])
        ->and($sent[1]->getTextBody())->toContain('/unsubscribe/'.$tokens[$second->getKey()])
        ->and($sent[1]->getTextBody())->not->toContain((string) $tokens[$first->getKey()]);
});

test('the link in a queued message points at the campaign\'s own host, never the platform\'s', function (): void {
    // **The hazard CampaignHostTenancyBootstrapper exists for, arriving at the
    // consumer its docblock predicted.** A queued job has no request to take a
    // root URL from, so route() would fall back to APP_URL -- the central host,
    // where campaign routes are deliberately unreachable -- and every
    // unsubscribe link ever mailed would 404.
    //
    // **Two campaigns, and the second is the one that matters (L-21).** A URL
    // generator that captured the first campaign's host and served it to the
    // next would send one campaign's supporters to another campaign's site,
    // where their token names nobody.
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');
    $ridge = sendingCampaign('ridge-restoration');

    tenancy()->initialize($harbor);
    SendBlast::dispatch(committedBlastFor(['ama@harbor.test']), (string) $harbor->getKey());
    tenancy()->end();

    tenancy()->initialize($ridge);
    SendBlast::dispatch(committedBlastFor(['bo@ridge.test']), (string) $ridge->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();
    QueueWorker::runNextJob();

    $bodyFor = function (string $address) use ($sent): string {
        foreach ($sent as $message) {
            if ($message->getTo()[0]->getAddress() === $address) {
                return $message->getTextBody();
            }
        }

        return '';
    };

    expect($bodyFor('ama@harbor.test'))->toContain('http://harbor-cleanup.test')
        ->and($bodyFor('ama@harbor.test'))->not->toContain('ridge-restoration.test')
        ->and($bodyFor('bo@ridge.test'))->toContain('http://ridge-restoration.test')
        ->and($bodyFor('bo@ridge.test'))->not->toContain('harbor-cleanup.test');

    // And neither carries the central host, which is where an unsteered
    // generator would have sent both.
    $centralHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

    expect($bodyFor('ama@harbor.test'))->not->toContain($centralHost)
        ->and($bodyFor('bo@ridge.test'))->not->toContain($centralHost)
        // The central host really is a different string, so the two assertions
        // above are not satisfied by it matching the campaign's own.
        ->and($centralHost)->not->toBe('harbor-cleanup.test');
});

test('following the link from the message takes the supporter off the list, and the next blast misses them', function (): void {
    // **The whole path, end to end and in order**: a send, the message it
    // produced, the link a person would click in it, and the next send not
    // reaching them. Everything else in this step tests one joint of that; this
    // is the only test that walks all of it, and it is the definition of done
    // stated as behaviour.
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    SendBlast::dispatch(committedBlastFor(['ama@harbor.test', 'bo@harbor.test']), (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(2);

    // Read out of the message as a supporter reads it, rather than rebuilt from
    // the token -- which would test this file's own arithmetic instead of what
    // was actually mailed.
    $body = '';
    foreach ($sent as $message) {
        if ($message->getTo()[0]->getAddress() === 'ama@harbor.test') {
            $body = $message->getTextBody();
        }
    }

    expect(preg_match('~https?://\S+/unsubscribe/[0-9a-fA-F-]{36}~', $body, $matches))->toBe(1);

    // The unsubscribe limiter is caller-keyed and platform-wide by design
    // (L-24), so its budget carries across files in one process.
    app('cache')->driver()->flush();

    $this->post($matches[0])->assertRedirect();

    tenancy()->initialize($harbor);

    // **The withdrawal is attributed to the copy whose link was clicked**, and
    // this is the only place that is asserted against a link that really was
    // mailed rather than one read out of a row. The recipient row it names is
    // ama's copy of the first blast, which is the message that prompted it.
    $amaCopy = DB::table('blast_recipients')
        ->join('supporters', 'supporters.id', '=', 'blast_recipients.supporter_id')
        ->where('supporters.email', 'ama@harbor.test')
        ->value('blast_recipients.id');

    expect(DB::table('unsubscribes')->pluck('blast_recipient_id')->all())->toBe([$amaCopy]);

    expect(Supporter::query()->whereEmailMatches('ama@harbor.test')->sole()->subscription_status)
        ->toBe(SubscriptionStatus::Unsubscribed)
        ->and(Supporter::query()->whereEmailMatches('bo@harbor.test')->sole()->subscription_status)
        ->toBe(SubscriptionStatus::Subscribed);

    // A second blast, written after they left. The audience is a rule evaluated
    // at send (D-14), so this is where that decision pays for itself.
    $second = Blast::factory()->queued()->create([
        'subject' => 'Second meeting',
        'body' => 'Another Thursday.',
    ]);

    SendBlast::dispatch($second, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(3);

    // The third message went to the one who stayed, and no fourth exists.
    expect($sent[2]->getTo()[0]->getAddress())->toBe('bo@harbor.test');

    tenancy()->initialize($harbor);

    expect(DB::table('blast_recipients')->where('blast_id', $second->getKey())->count())->toBe(1);

    tenancy()->end();
});

test('a second attempt at the same send cannot widen who it reaches', function (): void {
    // **The measurement that decided D-27(a), turned into a guard.** Before the
    // freeze this exact sequence delivered to somebody who was never in the
    // committed audience: the send resolves its rule inside handle(), `tries`
    // is 3 and `retry_after` is 90 seconds, so any send longer than that is
    // released and re-entered -- and the unique index on blast_recipients
    // refuses a *duplicate* while saying nothing at all about an audience that
    // grew between one attempt and the next.
    //
    // Driven through the worker rather than handle(), because a job's campaign
    // is restored by a listener only the worker raises.
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);

    $inTheCommittedAim = Supporter::factory()->create([
        'email' => 'ama@harbor.test',
        'postcode' => '90210',
        'subscription_status' => SubscriptionStatus::Subscribed,
    ]);

    // Never in the committed audience, and admitted only by the edit below.
    Supporter::factory()->create([
        'email' => 'bo@harbor.test',
        'postcode' => '02139',
        'subscription_status' => SubscriptionStatus::Subscribed,
    ]);

    $segment = Segment::factory()->narrowedToPostcodes(['902'])->create(['name' => 'Dockside streets']);
    $blast = Blast::factory()->aimedAtSegment($segment)->queued()->create(['subject' => 'Dockside works begin']);

    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJobs(1);

    expect($sent)->toHaveCount(1);

    // The segment is re-aimed somewhere disjoint between the two attempts --
    // an ordinary, permitted act, which is the whole reason the blast had to
    // keep its own copy rather than the edit being refused.
    tenancy()->initialize($harbor);
    $segment->update(['postcode_prefixes' => ['021']]);

    // The second attempt. Not a double-click, which the controller makes
    // impossible: this is what the queue itself does to a long send.
    SendBlast::dispatch($blast->fresh(), (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJobs(1);

    // Still one message, and still to the person the campaign committed to
    // reaching. Asserted on who rather than only how many, because a count
    // alone would pass if the retry had reached the wrong person instead.
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getTo()[0]->getAddress())->toBe('ama@harbor.test');

    tenancy()->initialize($harbor);

    expect(DB::table('blast_recipients')->count())->toBe(1)
        ->and(DB::table('blast_recipients')->value('supporter_id'))->toBe($inTheCommittedAim->getKey())
        // And the segment really did move, so this is a difference rather than
        // two readings of an unchanged row.
        ->and($segment->fresh()->postcode_prefixes)->toBe(['021'])
        ->and($blast->fresh()->committed_prefixes)->toBe(['902']);
});

/**
 * Sign an Owner in for real, on their campaign's own hostname.
 *
 * Named apart from the identical helper in
 * CampaignBlastSegmentHttpIsolationTest because a global function cannot be
 * declared twice in one process and both files run in this suite.
 */
function signInForSend(string $host, string $email): void
{
    Auth::forgetGuards();

    test()->post('http://'.$host.'/login', [
        'email' => $email,
        'password' => 'password',
    ])->assertRedirect();
}

test('a district blast reaches the ZIP codes its seat claims and not the ones its boundary crosses', function (): void {
    // **Phase 4 exit criterion 3, asked of the send rather than of the query.**
    // The audience tests prove the rule selects the right rows; this proves the
    // messages went to the right inboxes, through the commit that froze the aim
    // and a worker that read the frozen list back -- the path a campaign
    // actually uses, with nothing standing in for anything.
    //
    // The three supporters are chosen to make the exclusion mean something.
    // 02141 lies wholly inside MA-07 and is claimed for it; 02139 straddles
    // MA-05 and MA-07, so the product refuses to place it and the blast must
    // miss that person even though they are two streets away; 90210 is in
    // another state entirely and is the control for "narrowed at all".
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);

    User::factory()->owner()->create(['email' => 'operator@harbor-cleanup.test']);

    foreach ([
        'placed@harbor.test' => '02141',
        'crossing@harbor.test' => '02139',
        'elsewhere@harbor.test' => '90210',
    ] as $address => $postcode) {
        Supporter::factory()->create([
            'email' => $address,
            'postcode' => $postcode,
            'subscription_status' => SubscriptionStatus::Subscribed,
        ]);
    }

    $segment = Segment::factory()->inDistrict('MA-07')->create(['name' => 'Home district list']);
    $blast = Blast::factory()->aimedAtSegment($segment)->create([
        'subject' => 'Constituent meeting',
        'body' => 'Come to the meeting on Thursday.',
    ]);

    tenancy()->end();

    // Committed through the route an operator uses, so the frozen ZIP codes are
    // the product's own reading of the relation rather than a list this test
    // wrote and then checked itself against.
    signInForSend('harbor-cleanup.test', 'operator@harbor-cleanup.test');

    $this->post('http://harbor-cleanup.test/blasts/'.$blast->getKey().'/send')
        ->assertRedirect();

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getTo()[0]->getAddress())->toBe('placed@harbor.test');

    tenancy()->initialize($harbor);

    $committed = Blast::query()->sole();

    expect($committed->status)->toBe(BlastStatus::Sent)
        // What it froze, and the boundary-crossing ZIP code is not in it: the
        // claim is refused at the source rather than filtered at the send.
        ->and($committed->committed_zip_codes)->toContain('02141')
        ->and($committed->committed_zip_codes)->not->toContain('02139')
        ->and($committed->committed_prefixes)->toBeNull()
        // And the record of who it reached names one person.
        ->and(DB::table('blast_recipients')->count())->toBe(1);

    // **The control, in the same campaign in the same run.** Without it every
    // assertion above is satisfied by a campaign whose other two supporters
    // were never sendable -- unsubscribed, mis-seeded, or absent. A blast
    // aimed at nobody in particular reaches all three.
    $everyone = Blast::factory()->queued()->create([
        'subject' => 'Everyone',
        'body' => 'A second Thursday.',
    ]);

    SendBlast::dispatch($everyone, (string) $harbor->getKey());

    tenancy()->end();

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(4);

    $reached = [];

    foreach ($sent as $message) {
        $reached[] = $message->getTo()[0]->getAddress();
    }

    expect(array_slice($reached, 1))->toEqualCanonicalizing([
        'placed@harbor.test', 'crossing@harbor.test', 'elsewhere@harbor.test',
    ]);
});

/**
 * Commit Harbor's MA-07 blast through the route an operator uses, with one
 * supporter placed in the seat and one whose ZIP code crosses its boundary.
 *
 * Returns the committed blast's id, with tenancy ended and the job waiting.
 * Named for this file alone because a global function cannot be declared twice
 * in one process, and a single-file run would not show the collision.
 */
function commitHomeDistrictBlast(Tenant $harbor): int
{
    tenancy()->initialize($harbor);

    User::factory()->owner()->create(['email' => 'operator@harbor-cleanup.test']);

    foreach (['placed@harbor.test' => '02141', 'crossing@harbor.test' => '02139'] as $address => $postcode) {
        Supporter::factory()->create([
            'email' => $address,
            'postcode' => $postcode,
            'subscription_status' => SubscriptionStatus::Subscribed,
        ]);
    }

    $segment = Segment::factory()->inDistrict('MA-07')->create(['name' => 'Home district list']);
    $blast = Blast::factory()->aimedAtSegment($segment)->create();

    tenancy()->end();

    signInForSend('harbor-cleanup.test', 'operator@harbor-cleanup.test');

    test()->post('http://harbor-cleanup.test/blasts/'.$blast->getKey().'/send')
        ->assertRedirect();

    return $blast->getKey();
}

/**
 * Stand in for a release that replaced the shipped relation: the shipped file
 * is stood aside and these ZCTAs written where it was, or nothing at all when
 * given null. afterEach() puts the shipped file back.
 *
 * App\Districts\ZctaDistricts reads the file on every call, so this is what a
 * deploy looks like to the code that reads it. The file itself is moved rather
 * than the resources directory, because resource_path() is derived from the
 * base path and cannot be pointed elsewhere on its own.
 *
 * @param  array<string, list<string>>|null  $zctas
 */
function deployDistrictRelation(?array $zctas): void
{
    $path = resource_path(ZctaDistricts::fileFor(ZctaDistricts::SHIPPED_CONGRESS));
    $shipped = ZctaDistricts::shipped();

    rename($path, $path.'.shipped');

    if ($zctas !== null) {
        file_put_contents($path, ZctaDistricts::encode($shipped->congress(), $shipped->publishedOn(), $shipped->source(), $shipped->sourceSha256(), $zctas));
    }
}

test('a map redrawn between the commit and the send moves nobody the blast was committed to', function (): void {
    // **D-38's whole claim, asked of a changed map rather than of the code
    // that makes it true.** Committing froze the ZIP codes MA-07 claimed; the
    // relation is then replaced by one in which 02141 has moved to MA-05 and
    // 02139 lies wholly inside MA-07 -- so a send that worked its audience out
    // again would reach the other supporter, and one that replays what it
    // froze reaches the same one.
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');
    $blastId = commitHomeDistrictBlast($harbor);

    deployDistrictRelation(['02139' => ['2507'], '02141' => ['2505']]);

    // The redeploy took effect, so a green result below is not a relation the
    // test failed to replace.
    expect(ZctaDistricts::shipped()->districtsTouching('02141'))->toBe(['2505']);

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getTo()[0]->getAddress())->toBe('placed@harbor.test');

    tenancy()->initialize($harbor);

    expect(Blast::query()->findOrFail($blastId)->status)->toBe(BlastStatus::Sent);
});

test('a send never opens the district relation, so a worker pays nothing for it', function (): void {
    // **The worker reads the list the commit froze, and nothing else about
    // districts.** The relation is about 14 ms and 11 MB per read; a send that
    // opened it would pay that per job, for a list it already holds. Removing
    // the relation outright makes any read a failed send rather than a cost
    // nobody measures.
    $sent = messagesSent();

    $harbor = sendingCampaign('harbor-cleanup');
    $blastId = commitHomeDistrictBlast($harbor);

    deployDistrictRelation(null);

    expect(fn () => ZctaDistricts::shipped())->toThrow(RuntimeException::class);

    QueueWorker::runNextJob();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getTo()[0]->getAddress())->toBe('placed@harbor.test');

    tenancy()->initialize($harbor);

    expect(Blast::query()->findOrFail($blastId)->status)->toBe(BlastStatus::Sent);
});

// campaignColumnsHolding() lives in tests/Pest.php, because a campaign-suite
// file now asks the same question of an operator and a global function cannot
// be declared twice.

test('erasing a supporter a district blast reached leaves them nowhere in the campaign\'s database', function (): void {
    // **The seventh-home question, asked by running a deletion.** A district
    // send adds a column the erasure path does not touch --
    // `blasts.committed_zip_codes` -- and a recipient row. The frozen column is
    // filled from the relation rather than from anybody's row, so this is the
    // measurement behind that claim: after the supporter is removed through the
    // route an operator uses, neither their address nor their unsubscribe token
    // is in any column of any table, and what the campaign keeps is the
    // district's ZIP codes and a keyless record that a message went.

    $harbor = sendingCampaign('harbor-cleanup');
    $blastId = commitHomeDistrictBlast($harbor);

    QueueWorker::runNextJob();

    tenancy()->initialize($harbor);

    $placed = Supporter::query()->where('email', 'placed@harbor.test')->sole();
    $token = (string) $placed->unsubscribe_token;
    $frozen = Blast::query()->findOrFail($blastId)->committed_zip_codes;

    // Present before the deletion, so an empty result below is the deletion
    // rather than a search that could find nothing.
    expect(campaignColumnsHolding('placed@harbor.test'))->toBe(['supporters.email'])
        ->and(campaignColumnsHolding($token))->toBe(['supporters.unsubscribe_token']);

    tenancy()->end();

    test()->delete('http://harbor-cleanup.test/supporters/'.$placed->getKey())
        ->assertRedirect();

    tenancy()->initialize($harbor);

    expect(campaignColumnsHolding('placed@harbor.test'))->toBe([])
        ->and(campaignColumnsHolding($token))->toBe([])
        ->and(Blast::query()->findOrFail($blastId)->committed_zip_codes)->toBe($frozen)
        ->and(DB::table('blast_recipients')->whereNull('supporter_id')->whereNotNull('sent_at')->count())->toBe(1);
});

test('erasing a supporter who withdrew keeps the withdrawal and leaves nobody in it', function (): void {
    // **D-49's first half, asked by running a deletion against the schema.**
    // The same scan as the district erasure above, drawn from
    // information_schema, so `unsubscribes` is searched because it exists
    // rather than because anybody named it. The two rows are written straight
    // to the table rather than through the request, so that both shapes are
    // present at once: one following this supporter's copy of the blast, and
    // one that no link could attribute.
    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    User::factory()->owner()->create(['email' => 'operator@harbor-cleanup.test']);
    SendBlast::dispatch(committedBlastFor(['leaving@harbor.test', 'staying@harbor.test']), (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    tenancy()->initialize($harbor);

    $leaving = Supporter::query()->where('email', 'leaving@harbor.test')->sole();
    $token = (string) $leaving->unsubscribe_token;
    $copy = (int) DB::table('blast_recipients')->where('supporter_id', $leaving->getKey())->value('id');

    DB::table('unsubscribes')->insert([
        ['blast_recipient_id' => $copy, 'created_at' => now()],
        ['blast_recipient_id' => null, 'created_at' => now()],
    ]);

    // Present before the deletion, so an empty result below is the deletion
    // rather than a search that could find nothing.
    expect(campaignColumnsHolding('leaving@harbor.test'))->toBe(['supporters.email'])
        ->and(campaignColumnsHolding($token))->toBe(['supporters.unsubscribe_token']);

    tenancy()->end();

    signInForSend('harbor-cleanup.test', 'operator@harbor-cleanup.test');

    test()->delete('http://harbor-cleanup.test/supporters/'.$leaving->getKey())
        ->assertRedirect();

    tenancy()->initialize($harbor);

    expect(campaignColumnsHolding('leaving@harbor.test'))->toBe([])
        ->and(campaignColumnsHolding($token))->toBe([]);

    // **And what the campaign keeps is the withdrawal, still attributed.** The
    // row following their copy points at a recipient row that no longer says
    // who, which is D-10's answer arriving one table further out: the blast's
    // record of what happened after it stays true, and the person is gone
    // from it. Deleting the recipient row instead would take the withdrawal
    // with it, and the blast would afterwards claim nobody left.
    expect(DB::table('unsubscribes')->orderBy('id')->pluck('blast_recipient_id')->all())->toBe([$copy, null])
        ->and(DB::table('blast_recipients')->where('id', $copy)->value('supporter_id'))->toBeNull()
        ->and(DB::table('blast_recipients')->where('id', $copy)->value('sent_at'))->not->toBeNull();
});

/*
 * The pace (D-71): copies handed to the mailer no faster than the provider
 * accepts them, because SES drops a copy sent faster rather than delaying it
 * (Phase 7 Step 4, measurement 1).
 *
 * Time is frozen and Sleep faked in step with it, so each pause is exactly the
 * interval left after the time a send took, and a count of pauses is a count
 * of handovers after the first.
 */
test('a paced send hands copies over one interval apart, across campaigns in one worker', function (): void {
    $sent = messagesSent();

    // A fractional rate, one copy every two seconds, because a provider's quota
    // need not be whole and a cast to an integer would read this as zero.
    config(['mail.send_rate' => '0.5']);

    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);

    // Every handover takes 400 ms, so a pause that runs from one handover to
    // the next is 1,600 ms, and one added after the send would be 2,000 ms.
    Event::listen(MessageSending::class, fn () => $this->travel(400)->milliseconds());

    $harbor = sendingCampaign('harbor-cleanup');
    $ridge = sendingCampaign('ridge-restoration');

    tenancy()->initialize($harbor);
    $harborBlast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test', 'cai@harbor.test']);
    SendBlast::dispatch($harborBlast, (string) $harbor->getKey());

    tenancy()->initialize($ridge);
    $ridgeBlast = committedBlastFor(['dee@ridge.test', 'eli@ridge.test', 'fay@ridge.test']);
    SendBlast::dispatch($ridgeBlast, (string) $ridge->getKey());

    tenancy()->end();

    QueueWorker::runNextJobs(2);

    expect($sent)->toHaveCount(6);

    // Five pauses for six copies, not four. **The rate is the account's, not a
    // campaign's**, so Ridge's first copy waits on Harbor's last one: a pace
    // kept per job would let the two leave milliseconds apart in one worker.
    Sleep::assertSequence(array_map(fn (): Sleep => Sleep::for(1600)->milliseconds(), range(1, 5)));
});

test('a resumed paced send pauses per copy handed over, never per supporter skipped', function (): void {
    $sent = messagesSent();

    config(['mail.send_rate' => '1']);

    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test', 'cai@harbor.test', 'dee@harbor.test']);

    // Two of the four were reached by an earlier attempt, interleaved with the
    // two still owed, so a pause per supporter and a pause per handover differ.
    foreach (['ama@harbor.test', 'cai@harbor.test'] as $reached) {
        DB::table('blast_recipients')->insert([
            'blast_id' => $blast->getKey(),
            'supporter_id' => Supporter::query()->where('email', $reached)->sole()->getKey(),
            'sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    expect(array_map(fn (Email $m): string => $m->getTo()[0]->getAddress(), $sent->getArrayCopy()))
        ->toBe(['bo@harbor.test', 'dee@harbor.test']);

    Sleep::assertSequence([Sleep::for(1)->second()]);
});

test('a send with no rate set is unpaced', function (mixed $rate): void {
    $sent = messagesSent();

    config(['mail.send_rate' => $rate]);

    Sleep::fake();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test', 'cai@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    // Development and the suite send this way, and `.env.example` ships the
    // variable empty.
    expect($sent)->toHaveCount(3);

    Sleep::assertNeverSlept();
})->with([
    'unset' => [null],
    'empty' => [''],
]);

test('a rate that is not a positive number refuses the send before anybody is claimed', function (string $rate): void {
    $sent = messagesSent();

    config(['mail.send_rate' => $rate]);

    Sleep::fake();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test']);
    $job = new SendBlast($blast, (string) $harbor->getKey());
    dispatch($job);
    tenancy()->end();

    // Every attempt the job allows, because its own `$tries` outranks the
    // worker's: a refused attempt is released for another, and only the last
    // one fails the blast.
    QueueWorker::runNextJobs($job->tries);

    // Refused rather than read as unpaced: each value says somebody meant to
    // set a pace, and sending unpaced would lose every copy past the
    // provider's rate while the blast read Sent.
    expect($sent)->toHaveCount(0);

    Sleep::assertNeverSlept();

    tenancy()->initialize($harbor);

    $failed = Blast::query()->whereKey($blast->getKey())->sole();

    expect($failed->status)->toBe(BlastStatus::Failed)
        ->and($failed->failure_reason)->toContain('MAIL_SEND_RATE')
        ->and(DB::table('blast_recipients')->count())->toBe(0);
})->with([
    'zero' => ['0'],
    'negative' => ['-1'],
    // Read as 1 by a cast, which is why the check is for a number first.
    'not a number' => ['1/s'],
]);

/**
 * Send this test's mail through SES's own transport, answered by a stand-in
 * for AWS rather than by AWS.
 *
 * The mailer's config is merged into the SDK client's arguments, so a
 * `handler` there replaces the HTTP layer and nothing leaves the container --
 * the technique Step 2 measured outside a campaign. Credentials are
 * placeholders so the SDK never goes looking for real ones. Each reply hands
 * back one message id, in the order copies are handed over.
 *
 * @param  list<string>  $messageIds
 */
function sendThroughStandInSes(array $messageIds): MockHandler
{
    $handler = new MockHandler(array_map(
        fn (string $messageId): Result => new Result(['MessageId' => $messageId]),
        $messageIds,
    ));

    config([
        'mail.default' => 'ses',
        'mail.mailers.ses.handler' => $handler,
        'services.ses.key' => 'stand-in-key',
        'services.ses.secret' => 'stand-in-secret',
        'services.ses.region' => 'us-west-2',
    ]);

    return $handler;
}

/**
 * An id shaped like the ones SES returns: 60 characters, unique per message.
 */
function sesMessageId(int $n): string
{
    return sprintf('0101019a%08d-5f3c8e21-7a4b-4c2d-9e6f-1b2c3d4e5f60-000000', $n);
}

test('each copy keeps the id the provider gave it, and the central table names the campaign that sent it', function (): void {
    // **Untested before this file, and the reason it is two campaigns.** Step
    // 2 measured the id on SES's transport outside any campaign; tenancy
    // forgets resolved mailers when it enters and leaves one, so a worker
    // serving two campaigns is where a mailer or an id could be carried from
    // one send into the next.
    $handler = sendThroughStandInSes([sesMessageId(1), sesMessageId(2), sesMessageId(3)]);

    $harbor = sendingCampaign('harbor-cleanup');
    $ridge = sendingCampaign('ridge-restoration');

    tenancy()->initialize($harbor);
    $harborBlast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test']);
    SendBlast::dispatch($harborBlast, (string) $harbor->getKey());

    tenancy()->initialize($ridge);
    $ridgeBlast = committedBlastFor(['cai@ridge.test']);
    SendBlast::dispatch($ridgeBlast, (string) $ridge->getKey());

    tenancy()->end();

    QueueWorker::runNextJobs(2);

    // Every reply was asked for, so all three copies really went through the
    // SES transport rather than a mailer that stamps nothing.
    expect($handler->count())->toBe(0);

    tenancy()->initialize($harbor);
    $harborIds = DB::table('blast_recipients')
        ->join('supporters', 'supporters.id', '=', 'blast_recipients.supporter_id')
        ->pluck('blast_recipients.provider_message_id', 'supporters.email')
        ->all();

    tenancy()->initialize($ridge);
    $ridgeIds = DB::table('blast_recipients')
        ->join('supporters', 'supporters.id', '=', 'blast_recipients.supporter_id')
        ->pluck('blast_recipients.provider_message_id', 'supporters.email')
        ->all();

    tenancy()->end();

    // Each copy holds the id of its own handover, in the order the send walked
    // the audience -- not one id shared by a blast, and not the first
    // campaign's ids served to the second.
    expect($harborIds)->toBe([
        'ama@harbor.test' => sesMessageId(1),
        'bo@harbor.test' => sesMessageId(2),
    ])->and($ridgeIds)->toBe([
        'cai@ridge.test' => sesMessageId(3),
    ]);

    // And the central table resolves each id to the campaign that sent it,
    // which is all it holds.
    expect(ProviderMessage::query()->orderBy('provider_message_id')->pluck('tenant_id', 'provider_message_id')->all())->toBe([
        sesMessageId(1) => (string) $harbor->getKey(),
        sesMessageId(2) => (string) $harbor->getKey(),
        sesMessageId(3) => (string) $ridge->getKey(),
    ]);
});

test('a mailer that names no id keys nothing, and the copy still counts as sent', function (): void {
    // The suite's own `array` mailer, which is every send in development and
    // every other test here. It stamps no `X-SES-Message-ID`, so there is
    // nothing a notice could ever name, and saying so is a null rather than a
    // central row or a complaint in the log.
    Log::spy();

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    tenancy()->initialize($harbor);
    $copy = DB::table('blast_recipients')->sole();
    tenancy()->end();

    expect($copy->sent_at)->not->toBeNull()
        ->and($copy->provider_message_id)->toBeNull()
        ->and(ProviderMessage::query()->count())->toBe(0);

    Log::shouldNotHaveReceived('warning');
});

test('a copy the central table refuses still counts as sent, and the send goes on', function (): void {
    // **Two databases and no transaction between them (D-86's accepted cost).**
    // By the time the central row is written the provider has the message, so
    // failing the job would leave the rest of the blast unsent for the sake of
    // one copy's later notices. Forced here by an id the central table already
    // holds for another campaign -- the cheapest refusal to produce, standing
    // for any.
    Log::spy();

    sendThroughStandInSes([sesMessageId(1), sesMessageId(2)]);

    $harbor = sendingCampaign('harbor-cleanup');
    $ridge = sendingCampaign('ridge-restoration');

    ProviderMessage::query()->forceCreate([
        'provider_message_id' => sesMessageId(1),
        'tenant_id' => (string) $ridge->getKey(),
    ]);

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test', 'bo@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    tenancy()->initialize($harbor);

    // The refused copy went and says so, keeping the id the provider gave it;
    // the one after it was sent and keyed as if nothing had happened.
    expect(DB::table('blast_recipients')->whereNotNull('sent_at')->orderBy('id')->pluck('provider_message_id')->all())
        ->toBe([sesMessageId(1), sesMessageId(2)])
        ->and(Blast::query()->whereKey($blast->getKey())->sole()->status)->toBe(BlastStatus::Sent);

    tenancy()->end();

    // The earlier campaign's row is untouched, and the later copy is keyed.
    expect(ProviderMessage::query()->find(sesMessageId(1))?->tenant_id)->toBe((string) $ridge->getKey())
        ->and(ProviderMessage::query()->find(sesMessageId(2))?->tenant_id)->toBe((string) $harbor->getKey());

    // Said once, naming the campaign and the blast -- and never the id, which
    // is a join key to an address in the provider's records, nor the address.
    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message) use ($harbor, $blast): bool {
        return str_contains($message, (string) $harbor->getKey())
            && str_contains($message, 'blast '.$blast->getKey())
            && str_contains($message, 'SQLSTATE 23505')
            && ! str_contains($message, sesMessageId(1))
            && ! str_contains($message, 'ama@harbor.test');
    });
});

test('erasing a supporter forgets the id the provider gave their copy', function (): void {
    // **D-87's cost, asked by running a deletion.** The id is not an address,
    // but the provider's records and every notice it sends hold it beside the
    // address it went to, so a copy that kept it after its supporter was
    // erased would be a join key back to them -- the shape D-49 found in the
    // link token.
    sendThroughStandInSes([sesMessageId(1)]);

    $harbor = sendingCampaign('harbor-cleanup');

    tenancy()->initialize($harbor);
    $blast = committedBlastFor(['ama@harbor.test']);
    SendBlast::dispatch($blast, (string) $harbor->getKey());
    tenancy()->end();

    QueueWorker::runNextJob();

    tenancy()->initialize($harbor);
    User::factory()->owner()->create(['email' => 'operator@harbor-cleanup.test']);
    $supporter = Supporter::query()->where('email', 'ama@harbor.test')->sole();

    // Present before the deletion, so an empty result below is the deletion
    // rather than a search that could find nothing.
    expect(campaignColumnsHolding(sesMessageId(1)))->toBe(['blast_recipients.provider_message_id']);

    tenancy()->end();

    signInForSend('harbor-cleanup.test', 'operator@harbor-cleanup.test');

    test()->delete('http://harbor-cleanup.test/supporters/'.$supporter->getKey())
        ->assertRedirect();

    tenancy()->initialize($harbor);

    expect(campaignColumnsHolding(sesMessageId(1)))->toBe([])
        ->and(DB::table('blast_recipients')->whereNull('supporter_id')->whereNotNull('sent_at')->count())->toBe(1);
});

test('deleting a campaign removes every id it keyed centrally', function (): void {
    // A campaign's sending history must not outlive the campaign in the one
    // database every campaign shares.
    sendThroughStandInSes([sesMessageId(1), sesMessageId(2)]);

    $harbor = sendingCampaign('harbor-cleanup');
    $ridge = sendingCampaign('ridge-restoration');

    tenancy()->initialize($harbor);
    SendBlast::dispatch(committedBlastFor(['ama@harbor.test']), (string) $harbor->getKey());

    tenancy()->initialize($ridge);
    SendBlast::dispatch(committedBlastFor(['cai@ridge.test']), (string) $ridge->getKey());

    tenancy()->end();

    QueueWorker::runNextJobs(2);

    expect(ProviderMessage::query()->count())->toBe(2);

    $harbor->delete();

    // Only the deleted campaign's row goes.
    expect(ProviderMessage::query()->pluck('tenant_id')->all())->toBe([(string) $ridge->getKey()]);
});
