<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Http\Controllers\ContributorController;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ReportFiling;
use App\Models\ReportFilingAmendment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What recording an amended report needs two connections to show (D-158,
 * D-159).
 *
 * It can lengthen how long a donor's records are kept, and it writes to
 * neither the donor's row nor the filing's, so nothing an erasure holds would
 * stop it but the lock it takes on the filing. Asked here with a second
 * connection, for CampaignGovernanceLockTest's reason.
 *
 * Provisions its own campaign, for L-10's reason.
 */
beforeEach(function (): void {
    Artisan::call('migrate:fresh');
    Artisan::call('campaign:create', ['name' => 'Harbor Cleanup', 'domain' => 'harbor-cleanup.test']);

    // Erasable by the day first filed, and not by the amended one.
    $this->travelTo('2028-04-20 12:00:00');
    tenancy()->initialize(Tenant::query()->where('slug', 'harbor-cleanup')->firstOrFail());
    $this->actingAs(User::factory()->owner()->create());
    $this->donor = Contributor::factory()->create();
    Contribution::factory()->for($this->donor)->create(['received_on' => '2025-03-02']);
    $this->filing = ReportFiling::factory()->create(['close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15']);
    $this->amend = fn (): bool => ReportFiling::query()->findOrFail($this->filing->getKey())->amend('2025-05-20');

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
 * That the act was made to wait where it reads the filings under a lock, and
 * nowhere later: 55P03, lock_not_available.
 */
function expectWaitsToReadTheFiling(Closure $act, string $lock): void
{
    expect($act)->toThrow(function (QueryException $exception) use ($lock): void {
        expect($exception->getCode())->toBe('55P03')
            ->and($exception->getSql())->toStartWith('select')->toContain('"report_filings"', $lock);
    });
}

/**
 * Write an amended report on the second connection as ReportFiling::amend()
 * does, and leave it uncommitted.
 */
function amendFromRival(ReportFiling $filing, string $filedOn): void
{
    DB::connection('rival')->table('report_filings')->where('id', $filing->getKey())->lockForUpdate()->first();
    DB::connection('rival')->table('report_filing_amendments')->insert([
        'report_filing_id' => $filing->getKey(), 'filed_on' => $filedOn, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

test('an erasure waits for an amended report being written, and is then refused by its day', function (): void {
    $erase = fn () => app(ContributorController::class)->destroy($this->donor);
    amendFromRival($this->filing, '2025-05-20');

    expectWaitsToReadTheFiling($erase, 'for share');
    $this->assertModelExists($this->donor);

    DB::connection('rival')->commit();

    expect($erase)->toThrow(ValidationException::class, 'These records are kept through 2028-05-20.');
    $this->assertModelExists($this->donor);
});

test('an amended report waits for an erasure that has read the filings', function (): void {
    // What ContributorController holds while it decides.
    DB::connection('rival')->table('contributors')->where('id', $this->donor->getKey())->lockForUpdate()->first();
    DB::connection('rival')->table('report_filings')->sharedLock()->get();

    expectWaitsToReadTheFiling($this->amend, 'for update');
    expect(ReportFilingAmendment::query()->count())->toBe(0);

    DB::connection('rival')->rollBack();

    expect(($this->amend)())->toBeTrue()
        ->and(ReportFilingAmendment::query()->count())->toBe(1);
});

test('an amended report waits for a correction of its filing and of no other, and both are kept', function (): void {
    $other = ReportFiling::factory()->create(['close_of_books' => '2025-06-30', 'filed_on' => '2025-07-15']);
    DB::connection('rival')->table('report_filing_corrections')->insert([
        'report_filing_id' => $this->filing->getKey(), 'report_type' => 'april_quarterly',
        'close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::connection('rival')->table('report_filings')->where('id', $this->filing->getKey())->update(['filed_on' => '2025-04-10']);

    expectWaitsToReadTheFiling($this->amend, 'for update');
    // Only its own filing is locked, so another's amended report goes through.
    expect($other->amend('2025-08-20'))->toBeTrue();

    DB::connection('rival')->commit();

    expect(($this->amend)())->toBeTrue()
        ->and($this->filing->fresh()->typed()['filed_on'])->toBe('2025-04-10')
        ->and($this->filing->fresh()->corrections)->toHaveCount(1)
        ->and($this->filing->fresh()->lastAmendedOn())->toBe('2025-05-20');
});

test('a correction waits for an amended report of its filing, and both are kept', function (): void {
    $correct = fn (): bool => ReportFiling::query()->findOrFail($this->filing->getKey())->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-10');
    amendFromRival($this->filing, '2025-05-20');

    expectWaitsToReadTheFiling($correct, 'for update');

    DB::connection('rival')->commit();

    expect($correct())->toBeTrue()
        ->and($this->filing->fresh()->corrections)->toHaveCount(1)
        ->and($this->filing->fresh()->lastAmendedOn())->toBe('2025-05-20');
});

test('the same day written twice at once is held once', function (): void {
    amendFromRival($this->filing, '2025-05-20');

    expectWaitsToReadTheFiling($this->amend, 'for update');

    DB::connection('rival')->commit();

    // Refused as already held, and not by the database's index.
    expect(($this->amend)())->toBeFalse()
        ->and(ReportFilingAmendment::query()->count())->toBe(1);
});
