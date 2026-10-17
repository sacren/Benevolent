<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Http\Controllers\ContributorController;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ReportFiling;
use App\Models\ReportFilingCorrection;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What correcting a report filing needs two connections to show (D-150,
 * D-151).
 *
 * An erasure is decided by the filings, and a correction changes one, so
 * whichever comes second must wait for the first and then read what it left.
 * The erasure's lock on the donor's row does not do it: a correction of a
 * filing never touches a donor. Asked here with a second connection, for
 * CampaignGovernanceLockTest's reason.
 *
 * Provisions its own campaign, for L-10's reason.
 */
beforeEach(function (): void {
    Artisan::call('migrate:fresh');
    Artisan::call('campaign:create', ['name' => 'Harbor Cleanup', 'domain' => 'harbor-cleanup.test']);

    // Erasable by the date first typed, and not by the right one.
    $this->travelTo('2028-04-10 12:00:00');
    tenancy()->initialize(Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail());
    $this->actingAs(User::factory()->owner()->create());
    $this->donor = Contributor::factory()->create();
    Contribution::factory()->for($this->donor)->create(['received_on' => '2025-03-02']);
    $this->filing = ReportFiling::factory()->create(['close_of_books' => '2025-03-31', 'filed_on' => '2025-04-05']);

    config(['database.connections.rival' => config('database.connections.tenant')]);
    DB::connection('rival')->beginTransaction();
    DB::connection('tenant')->statement("set lock_timeout = '300ms'");
});

afterEach(function (): void {
    DB::purge('rival');
    tenancy()->end();

    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/**
 * That the act asked for a lock on the report filings and was made to wait:
 * 55P03, lock_not_available.
 */
function expectWaitsForFilings(Closure $act): void
{
    expect($act)->toThrow(function (QueryException $exception): void {
        expect($exception->getCode())->toBe('55P03')
            ->and($exception->getSql())->toContain('"report_filings"');
    });
}

test('an erasure waits for a correction being written, and is then refused by the corrected day', function (): void {
    $erase = fn () => app(ContributorController::class)->destroy($this->donor);
    DB::connection('rival')->table('report_filing_corrections')->insert([
        'report_filing_id' => $this->filing->getKey(), 'report_type' => 'april_quarterly',
        'close_of_books' => '2025-03-31', 'filed_on' => '2025-04-05', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::connection('rival')->table('report_filings')->where('id', $this->filing->getKey())->update(['filed_on' => '2025-04-15']);

    expectWaitsForFilings($erase);
    $this->assertModelExists($this->donor);

    DB::connection('rival')->commit();

    expect($erase)->toThrow(ValidationException::class, 'These records are kept through 2028-04-15.');
    $this->assertModelExists($this->donor);
});

test('a correction waits for another being written before it reads the filing, and then keeps what that one wrote', function (): void {
    // Without the lock it would read April 5, wait only at its own update, and
    // then keep April 5 a second time and lose April 20.
    DB::connection('rival')->table('report_filing_corrections')->insert([
        'report_filing_id' => $this->filing->getKey(), 'report_type' => 'april_quarterly',
        'close_of_books' => '2025-03-31', 'filed_on' => '2025-04-05', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::connection('rival')->table('report_filings')->where('id', $this->filing->getKey())->update(['filed_on' => '2025-04-20']);
    $correct = fn (): bool => ReportFiling::query()->findOrFail($this->filing->getKey())->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    // Refused at the read that takes the lock, not at the later update.
    expect($correct)->toThrow(function (QueryException $exception): void {
        expect($exception->getCode())->toBe('55P03')
            ->and($exception->getSql())->toStartWith('select')->toContain('"report_filings"', 'for update');
    });

    DB::connection('rival')->commit();

    expect($correct())->toBeTrue()
        ->and(ReportFilingCorrection::query()->orderBy('id')->get()->map(fn (ReportFilingCorrection $kept): string => $kept->filed_on->format('Y-m-d'))->all())
        ->toBe(['2025-04-05', '2025-04-20']);
});

test('a correction waits for an erasure that has read the filings, and a new filing does not', function (): void {
    // What ContributorController holds while it decides.
    DB::connection('rival')->table('contributors')->where('id', $this->donor->getKey())->lockForUpdate()->first();
    DB::connection('rival')->table('report_filings')->sharedLock()->get();
    $correct = fn (): bool => ReportFiling::query()->findOrFail($this->filing->getKey())->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    expectWaitsForFilings($correct);
    expect(ReportFilingCorrection::query()->count())->toBe(0);

    ReportFiling::factory()->create(['close_of_books' => '2025-06-30', 'filed_on' => '2025-07-15']);

    DB::connection('rival')->rollBack();

    expect($correct())->toBeTrue()
        ->and(ReportFilingCorrection::query()->count())->toBe(1);
});
