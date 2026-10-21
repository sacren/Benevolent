<?php

declare(strict_types=1);

namespace App\Donations;

use DateTimeImmutable;

/**
 * Which recorded report covers each of a contributor's contributions, how long
 * their records must be kept, and whether they may now be erased: the rule the
 * fourth donations slice computes (D-116), for an erasure that deletes the
 * rows (D-118) when an owner acts (D-119).
 *
 * Read at Phase 14 Step 2 (2026-12-21) from
 * https://www.fec.gov/help-candidates-and-committees/dates-and-deadlines/2026-reporting-dates/2026-quarterly-filers/:
 * "These dates indicate the end of the reporting period. A reporting period
 * always begins the day after the closing date of the last report filed. If
 * the committee is new and has not previously filed a report, the first report
 * must cover all reportable activity that occurred before the committee
 * registered up through the close of books for the first report due." And from
 * https://www.fec.gov/help-candidates-and-committees/keeping-records/: records
 * are kept "for three years from the filing date of the report to which they
 * relate."
 *
 * **A contribution relates to the report whose period holds its date of
 * receipt**: the first recorded report, in close-of-books order, whose close
 * of books falls on or after it. Ordering by close of books rather than by the
 * order the filings were recorded lets a forgotten filing be added later. **Of
 * two filings with one close of books, the one whose latest day is later
 * covers**, whether that day is its filing date or an amended report's
 * (D-159). Two that stand cannot share one, but the list asked as it stood
 * before a correction can hold two (App\Donations\RecordedFilings, D-151), and
 * the later day keeps the records longer. **Kept through the third anniversary
 * of that latest day, erasable the day after.** From the 29th of February, the
 * anniversary is the 1st of March, the later of its two readings, so a record is
 * never erased early. **A contributor is erasable only when every contribution is
 * covered and the latest of those reports has expired**; one whose
 * contributions no recorded report covers yet is kept. Pre-election coverage
 * ("through the 20th day before the election") needs election dates the
 * product does not hold, so it is not modeled. **The three years run from the
 * latest day the report was filed, an amended one included** (D-156). No rule
 * was found that says whether an amended report starts them again
 * (App\Models\Contributor::retention()), so the longer reading is taken. A
 * contribution whose date was corrected is asked once for each date it had
 * (D-142). Nothing here is legal advice.
 */
final class RecordRetention
{
    /**
     * "for three years from the filing date".
     */
    public const int YEARS = 3;

    /**
     * Each contribution's covering filing, as an index into the filings given
     * (or null when none covers it), the last day the contributor's records
     * are kept and the filing that sets it, and whether they may be erased.
     *
     * @param  list<string>  $receivedOn  each contribution's date of receipt, `Y-m-d`
     * @param  list<array{close_of_books: string, filed_on: string, amended_on?: string|null}>  $filings  the campaign's recorded filings, in any order, each with the latest day it was amended
     * @param  string  $today  the date the rule is read on, `Y-m-d`
     * @return array{covered_by: list<int|null>, kept_through: string|null, kept_by: int|null, erasable: bool}
     */
    public static function of(array $receivedOn, array $filings, string $today): array
    {
        $byCloseOfBooks = array_keys($filings);
        usort($byCloseOfBooks, fn (int $a, int $b): int => [$filings[$a]['close_of_books'], self::lastFiledOn($filings[$b])] <=> [$filings[$b]['close_of_books'], self::lastFiledOn($filings[$a])]);

        $coveredBy = array_map(function (string $date) use ($byCloseOfBooks, $filings): ?int {
            foreach ($byCloseOfBooks as $index) {
                if ($filings[$index]['close_of_books'] >= $date) {
                    return $index;
                }
            }

            return null;
        }, $receivedOn);

        $keptThrough = null;
        $keptBy = null;
        foreach (array_unique(array_filter($coveredBy, fn (?int $index): bool => $index !== null)) as $index) {
            $until = (new DateTimeImmutable(self::lastFiledOn($filings[$index])))->modify('+'.self::YEARS.' years')->format('Y-m-d');
            if ($keptThrough === null || $until > $keptThrough) {
                $keptThrough = $until;
                $keptBy = $index;
            }
        }

        return [
            'covered_by' => $coveredBy,
            'kept_through' => $keptThrough,
            'kept_by' => $keptBy,
            'erasable' => ! in_array(null, $coveredBy, true) && ($keptThrough === null || $today > $keptThrough),
        ];
    }

    /**
     * The latest day a report was filed. A filing date can be corrected past
     * an amended report's day, so neither is later by itself.
     *
     * @param  array{close_of_books: string, filed_on: string, amended_on?: string|null}  $filing
     */
    private static function lastFiledOn(array $filing): string
    {
        return max($filing['filed_on'], $filing['amended_on'] ?? $filing['filed_on']);
    }
}
