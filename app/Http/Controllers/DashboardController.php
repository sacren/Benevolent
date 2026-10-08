<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Blasts\BlastAudience;
use App\Blasts\BlastStatus;
use App\Donations\BestEffortsFollowUp;
use App\Models\Blast;
use App\Models\Contribution;
use App\Models\Supporter;
use App\Models\SupporterImport;
use App\Models\User;
use App\Supporters\ImportStatus;
use App\Supporters\SubscriptionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page an operator lands on: what is waiting for them, what stopped, and
 * where the supporter list stands (D-132).
 *
 * **It reads and records nothing, and it owns no rule.** Every number here is
 * also stated by another page, so each is asked of the rule that page asks.
 *
 * **A part the operator may not see is absent from the data**, not hidden by
 * the page: each is asked of the policy that governs the page it repeats.
 *
 * **No person is named.** A follow-up is a number and a day. A message is its
 * subject and a list its file's name, as on their own pages.
 */
class DashboardController extends Controller
{
    /**
     * How long a message or a list that stopped is still stated (D-134). The
     * product's own choice and no rule's: neither ever leaves `failed`, so
     * without a limit one failure would stay on this page for good.
     */
    private const int STOPPED_DAYS = 30;

    public function __invoke(Request $request): Response
    {
        /** @var User $operator */
        $operator = $request->user();

        return Inertia::render('Dashboard', [
            ...($operator->can('viewAny', Supporter::class) ? ['supporters' => $this->supporters()] : []),
            ...($operator->can('viewAny', Blast::class) ? ['blasts' => $this->blasts()] : []),
            ...($operator->can('import', Supporter::class) ? ['imports' => $this->imports()] : []),
            ...($operator->can('viewAny', Contribution::class) ? ['followUps' => $this->followUps()] : []),
        ]);
    }

    /**
     * Where the list stands. Who may be mailed is App\Blasts\BlastAudience's
     * answer for a message aimed at nobody in particular, so this and the
     * compose page cannot disagree. The three add up to the whole list.
     *
     * @return array{mailable: int, unsubscribed: int, bounced: int}
     */
    private function supporters(): array
    {
        return [
            'mailable' => BlastAudience::size(new Blast),
            'unsubscribed' => Supporter::query()->where('subscription_status', SubscriptionStatus::Unsubscribed)->count(),
            'bounced' => Supporter::query()->where('subscription_status', SubscriptionStatus::Bounced)->count(),
        ];
    }

    /**
     * Messages committed to sending and not finished, and those that stopped.
     * A draft is not waiting: leaving one unsent is a choice this product
     * cannot tell from forgetting (D-133).
     *
     * @return array{waiting: list<array{id: int, subject: string, status: string, queued_at: string|null}>, stopped: list<array{id: int, subject: string, finished_at: string|null}>}
     */
    private function blasts(): array
    {
        return [
            'waiting' => array_values(Blast::query()
                ->whereIn('status', [BlastStatus::Queued, BlastStatus::Sending])
                ->orderBy('queued_at')
                ->orderBy('id')
                ->get(['id', 'subject', 'status', 'queued_at'])
                ->map(fn (Blast $blast): array => [
                    'id' => $blast->id,
                    'subject' => $blast->subject,
                    'status' => $blast->status->value,
                    'queued_at' => $blast->queued_at?->toJSON(),
                ])
                ->all()),
            'stopped' => array_values(Blast::query()
                ->where('status', BlastStatus::Failed)
                ->where('finished_at', '>=', now()->subDays(self::STOPPED_DAYS))
                ->orderByDesc('finished_at')
                ->orderByDesc('id')
                ->get(['id', 'subject', 'finished_at'])
                ->map(fn (Blast $blast): array => [
                    'id' => $blast->id,
                    'subject' => $blast->subject,
                    'finished_at' => $blast->finished_at?->toJSON(),
                ])
                ->all()),
        ];
    }

    /**
     * Uploaded lists not finished, and those that stopped.
     *
     * One still awaiting its columns is waiting only while its file is held:
     * once supporters:prune-import-files has taken the file, starting it can
     * only fail, so nothing is left for the operator to do (D-133).
     *
     * @return array{waiting: list<array{id: int, original_filename: string, status: string, created_at: string|null}>, stopped: list<array{id: int, original_filename: string, finished_at: string|null}>}
     */
    private function imports(): array
    {
        return [
            'waiting' => array_values(SupporterImport::query()
                ->where(fn (Builder $query): Builder => $query
                    ->whereIn('status', [ImportStatus::Pending, ImportStatus::Running])
                    ->orWhere(fn (Builder $query): Builder => $query
                        ->where('status', ImportStatus::AwaitingMapping)
                        ->whereNotNull('stored_path')))
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(['id', 'original_filename', 'status', 'created_at'])
                ->map(fn (SupporterImport $import): array => [
                    'id' => $import->id,
                    'original_filename' => $import->original_filename,
                    'status' => $import->status->value,
                    'created_at' => $import->created_at?->toJSON(),
                ])
                ->all()),
            'stopped' => array_values(SupporterImport::query()
                ->where('status', ImportStatus::Failed)
                ->where('finished_at', '>=', now()->subDays(self::STOPPED_DAYS))
                ->orderByDesc('finished_at')
                ->orderByDesc('id')
                ->get(['id', 'original_filename', 'finished_at'])
                ->map(fn (SupporterImport $import): array => [
                    'id' => $import->id,
                    'original_filename' => $import->original_filename,
                    'finished_at' => $import->finished_at?->toJSON(),
                ])
                ->all()),
        ];
    }

    /**
     * How many best-efforts follow-ups are due, and the nearest last day.
     *
     * **Only contributions received within the rule's own days are asked**
     * (D-136): App\Donations\BestEffortsFollowUp calls nothing `due` after
     * its last day, so an older one cannot be. Each is asked with its
     * contributor's whole history, which the election-cycle total needs. If
     * that rule ever lets an older contribution be due, this must widen.
     *
     * Missed ones are not counted (D-135): they never clear, and finding them
     * means asking every contribution ever recorded.
     *
     * @return array{due: int, nearest_due_by: string|null}
     */
    private function followUps(): array
    {
        $today = now();

        $dueBy = Contribution::query()
            ->where('received_on', '>=', $today->copy()->subDays(BestEffortsFollowUp::DAYS)->format('Y-m-d'))
            ->with(['contributor.contributions', 'contributor.answers', 'followUpRequests'])
            ->get()
            ->map(fn (Contribution $contribution): array => $contribution->followUp($today->format('Y-m-d')))
            ->where('follow_up', 'due')
            ->pluck('follow_up_due_by');

        return [
            'due' => $dueBy->count(),
            'nearest_due_by' => $dueBy->min(),
        ];
    }
}
