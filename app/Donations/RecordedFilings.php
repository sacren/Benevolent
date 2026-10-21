<?php

declare(strict_types=1);

namespace App\Donations;

use App\Models\ReportFiling;
use App\Models\ReportFilingCorrection;

/**
 * The reports a campaign recorded filing, as they stand and as the list stood
 * before each correction (D-151).
 *
 * A correction can move how long every donor a report covers is kept, and
 * which of two typed values is the true one the product cannot know. So
 * App\Models\Contributor::retention() asks every list that ever stood and the
 * longest answer wins. **A list that stood, never a mix of values that did not
 * stand together**, and each holds every filing recorded since, because a
 * filing recorded late is a report the campaign had filed. **So does the day a
 * filing was last amended** (D-159): an amended report belongs to its filing,
 * whatever close of books or filing date was typed for it at the time.
 *
 * Read once for a page and asked for each contributor on it. It runs no
 * query: the filings come with their corrections and
 * amended reports loaded.
 */
final readonly class RecordedFilings
{
    /**
     * The filings as App\Donations\RecordRetention reads them, once for each
     * list that stood: the one that stands first, then back through the
     * corrections, each with the correction that ended it. One equal to a
     * later list is left out, since it can only repeat that one's answer.
     *
     * @var non-empty-list<array{filings: list<array{close_of_books: string, filed_on: string, amended_on: string|null}>, ended_by: array{filing: ReportFiling, correction: ReportFilingCorrection}|null}>
     */
    public array $lists;

    /**
     * @param  list<ReportFiling>  $filings  every filing the campaign recorded, with its corrections and amended reports
     */
    public function __construct(public array $filings)
    {
        $list = array_map(fn (ReportFiling $filing): array => [...$filing->retentionInput(), 'amended_on' => $filing->lastAmendedOn()], $filings);
        $lists = [['filings' => $list, 'ended_by' => null]];

        $corrections = [];
        foreach ($filings as $index => $filing) {
            foreach ($filing->corrections as $correction) {
                $corrections[$correction->id] = [$index, $correction];
            }
        }
        krsort($corrections);

        // Undone from the last to the first, each gives the list it ended.
        foreach ($corrections as [$index, $correction]) {
            $typed = $correction->typed();
            $list = array_values(array_replace($list, [$index => [...$list[$index], 'close_of_books' => $typed['close_of_books'], 'filed_on' => $typed['filed_on']]]));

            if (! in_array($list, array_column($lists, 'filings'), true)) {
                $lists[] = ['filings' => $list, 'ended_by' => ['filing' => $filings[$index], 'correction' => $correction]];
            }
        }

        $this->lists = $lists;
    }
}
