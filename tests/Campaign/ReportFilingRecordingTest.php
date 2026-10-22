<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Models\AuditEntry;
use App\Models\ReportFiling;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * An owner records a report the campaign filed, and the list shows the period
 * each filing covers (D-116). The coverage and retention rule's own boundaries
 * are proven in tests/Unit/Donations/RecordRetentionTest.php; here the fixtures
 * sit on both sides of what only the form and the page decide: which dates can
 * have happened, which close of books is already taken, and the order the
 * periods are read in.
 *
 * Read at Phase 14 Step 2 (2026-12-21) from the FEC's 2026 quarterly filers
 * page: "A reporting period always begins the day after the closing date of
 * the last report filed", and the first report covers everything "up through
 * the close of books for the first report due". Nothing here is legal advice.
 */

/**
 * A filing as the form posts it.
 *
 * @param  array<string, string|null>  $overrides
 * @return array<string, string|null>
 */
function reportFilingForm(array $overrides = []): array
{
    return [
        'report_type' => 'april_quarterly',
        'close_of_books' => '2026-03-31',
        'filed_on' => '2026-04-15',
        ...$overrides,
    ];
}

beforeEach(function (): void {
    $this->travelTo('2026-06-15 12:00:00');
});

test('an owner records a filing, with its type, its close of books and its filing date', function (): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)
        ->post($this->campaignUrl('report-filings'), reportFilingForm())
        ->assertRedirect(route('report-filings.index'));

    $filing = ReportFiling::query()->sole();

    expect($filing->report_type)->toBe(ReportType::AprilQuarterly)
        ->and($filing->close_of_books->format('Y-m-d'))->toBe('2026-03-31')
        ->and($filing->filed_on->format('Y-m-d'))->toBe('2026-04-15');
});

test('the form offers the reports the pages name for a House committee, and only those', function (): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->get($this->campaignUrl('report-filings/create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('report-filings/Create')
            ->where('report_types', [
                'april_quarterly',
                'july_quarterly',
                'october_quarterly',
                'year_end',
                'pre_election',
                'post_general',
            ])
        );
});

test('a report type the pages do not name is refused', function (string $type): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)
        ->post($this->campaignUrl('report-filings'), reportFilingForm(['report_type' => $type]))
        ->assertInvalid(['report_type' => 'The selected report type is invalid.']);

    expect(ReportFiling::query()->count())->toBe(0);
})->with([
    'a monthly report' => ['monthly'],
    'the case changed' => ['APRIL_QUARTERLY'],
]);

test('a filing whose close of books or filing date cannot have happened is refused', function (array $overrides, string $field, string $message): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)
        ->post($this->campaignUrl('report-filings'), reportFilingForm($overrides))
        ->assertInvalid([$field => $message]);

    expect(ReportFiling::query()->count())->toBe(0);
})->with([
    'closed tomorrow' => [['close_of_books' => '2026-06-16', 'filed_on' => '2026-06-15'], 'close_of_books', 'The close of books field must be a date before or equal to today.'],
    'filed the day before its close of books' => [['close_of_books' => '2026-03-31', 'filed_on' => '2026-03-30'], 'filed_on', 'The date filed field must be a date after or equal to close of books.'],
    'filed tomorrow' => [['close_of_books' => '2026-03-31', 'filed_on' => '2026-06-16'], 'filed_on', 'The date filed field must be a date before or equal to today.'],
    'close of books not a date' => [['close_of_books' => 'March 31st'], 'close_of_books', 'The close of books field must match the format Y-m-d.'],
]);

test('a filing closed today and filed today, or filed on its own close of books, is recorded', function (string $closeOfBooks, string $filedOn): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)
        ->post($this->campaignUrl('report-filings'), reportFilingForm(['close_of_books' => $closeOfBooks, 'filed_on' => $filedOn]))
        ->assertRedirect(route('report-filings.index'));

    $filing = ReportFiling::query()->sole();

    expect($filing->close_of_books->format('Y-m-d'))->toBe($closeOfBooks)
        ->and($filing->filed_on->format('Y-m-d'))->toBe($filedOn);
})->with([
    'closed and filed today' => ['2026-06-15', '2026-06-15'],
    'filed on its close of books' => ['2026-03-31', '2026-03-31'],
]);

test('a second filing with a close of books already recorded is refused with its message, and the day after is recorded', function (): void {
    // Two filings with one close of books would leave it ambiguous which of
    // them a contribution relates to, so its three years could not be read.
    $owner = User::factory()->owner()->create();
    ReportFiling::factory()->create(['close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15']);

    $this->actingAs($owner)
        ->post($this->campaignUrl('report-filings'), reportFilingForm(['report_type' => 'pre_election', 'filed_on' => '2026-04-20']))
        ->assertInvalid(['close_of_books' => 'A filing with this close of books is already recorded. If this is that report filed again to amend it, record it from the list of filings as an amended report.']);

    expect(ReportFiling::query()->count())->toBe(1);

    $this->actingAs($owner)
        ->post($this->campaignUrl('report-filings'), reportFilingForm(['report_type' => 'pre_election', 'close_of_books' => '2026-04-01', 'filed_on' => '2026-04-20']))
        ->assertRedirect(route('report-filings.index'));

    expect(ReportFiling::query()->count())->toBe(2);
});

test('the list shows the filings by close of books, each with the first day of the period it covers', function (): void {
    // Recorded out of close-of-books order, so a list read in the order of
    // recording, or a period begun from the filing recorded before it, fails.
    $owner = User::factory()->owner()->create();
    $july = ReportFiling::factory()->create([
        'report_type' => ReportType::JulyQuarterly,
        'close_of_books' => '2026-06-30',
        'filed_on' => '2026-07-15',
    ]);
    $yearEnd = ReportFiling::factory()->create([
        'report_type' => ReportType::YearEnd,
        'close_of_books' => '2025-12-31',
        'filed_on' => '2026-01-31',
    ]);
    $april = ReportFiling::factory()->create([
        'report_type' => ReportType::AprilQuarterly,
        'close_of_books' => '2026-03-31',
        'filed_on' => '2026-04-15',
    ]);
    $this->travelTo('2026-08-01 12:00:00');

    $this->actingAs($owner)->get($this->campaignUrl('report-filings'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('report-filings/Index')
            ->where('filings', [
                [
                    'id' => $yearEnd->getKey(),
                    'report_type' => 'year_end',
                    // The earliest recorded filing covers everything before
                    // its close of books.
                    'covers_from' => null,
                    'close_of_books' => '2025-12-31',
                    'filed_on' => '2026-01-31',
                    'amended_on' => [],
                    'corrections' => [],
                ],
                [
                    'id' => $april->getKey(),
                    'report_type' => 'april_quarterly',
                    'covers_from' => '2026-01-01',
                    'close_of_books' => '2026-03-31',
                    'filed_on' => '2026-04-15',
                    'amended_on' => [],
                    'corrections' => [],
                ],
                [
                    'id' => $july->getKey(),
                    'report_type' => 'july_quarterly',
                    'covers_from' => '2026-04-01',
                    'close_of_books' => '2026-06-30',
                    'filed_on' => '2026-07-15',
                    'amended_on' => [],
                    'corrections' => [],
                ],
            ])
        );
});

test('a refused filing puts none of its input in the application log (deferral 34)', function (): void {
    // A filing names no person, but the rule is read the same way for every
    // form that refuses: the log's bytes before and after, with a canary.
    $owner = User::factory()->owner()->create();
    $log = (string) config('logging.channels.single.path');
    clearstatcache(true, $log);
    $before = is_file($log) ? filesize($log) : 0;

    $needle = 'needle-'.Str::random(12);

    $response = $this->actingAs($owner)->post($this->campaignUrl('report-filings'), reportFilingForm([
        'report_type' => $needle,
    ]));

    $canary = 'canary-'.Str::random(12);
    Log::info($canary);

    clearstatcache(true, $log);
    $appended = (string) file_get_contents($log, offset: $before);

    expect($appended)->toContain($canary)
        ->and($appended)->not->toContain($needle)
        ->and(ReportFiling::query()->count())->toBe(0);

    $response->assertInvalid(['report_type']);
});

test('recording a filing writes no audit entry (deferral 10)', function (): void {
    // D-116: no AuditEvent per filing, so 10 returns to settled.
    $owner = User::factory()->owner()->create();
    $before = AuditEntry::query()->count();

    $this->actingAs($owner)
        ->post($this->campaignUrl('report-filings'), reportFilingForm())
        ->assertRedirect(route('report-filings.index'));

    expect($before)->toBeGreaterThan(0)
        ->and(ReportFiling::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe($before);
});
