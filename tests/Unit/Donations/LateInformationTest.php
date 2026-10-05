<?php

declare(strict_types=1);

use App\Donations\LateInformation;

/*
 * When a donor's occupation or employer arrived after the report that
 * disclosed the contribution was filed (D-125): "If any of the contributor
 * information is received after the contribution has been disclosed on a
 * regularly scheduled report" (11 CFR 104.7(b)(4)(i), read 2026-12-25 as of
 * 2026-12-22), for the "itemizable contributions" of (ii), and not for
 * "reports covering previous election cycles".
 *
 * Four conditions, each with a fixture on both sides. Nothing here is legal
 * advice.
 */

test('information is late when it arrived after the covering report was filed, in the contribution\'s own cycle', function (bool $itemized, ?string $filedOn, string $arrivedOn, array $late): void {
    expect(LateInformation::of('2026-03-02', $itemized, $filedOn, [$arrivedOn]))->toBe($late);
})->with([
    'the day after the filing' => [true, '2026-04-15', '2026-04-16', ['2026-04-16']],
    // The product holds dates, not times, and nothing read says which came first.
    'the day of the filing' => [true, '2026-04-15', '2026-04-15', []],
    'not itemized' => [false, '2026-04-15', '2026-04-16', []],
    'no recorded report covers it' => [true, null, '2026-04-16', []],
    'the last day of the cycle' => [true, '2026-04-15', '2026-11-03', ['2026-11-03']],
    'the first day of the next cycle' => [true, '2026-04-15', '2026-11-04', []],
]);

test('an arrival after every shipped cycle is not in the contribution\'s', function (): void {
    expect(LateInformation::of('2028-10-01', true, '2028-10-15', ['2028-11-07', '2028-11-08']))->toBe(['2028-11-07']);
});

test('each late day is named once, in order, and the timely ones are left out', function (): void {
    expect(LateInformation::of('2026-03-02', true, '2026-04-15', ['2026-05-20', '2026-04-10', '2026-04-20', '2026-05-20']))
        ->toBe(['2026-04-20', '2026-05-20']);
});
