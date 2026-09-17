<?php

declare(strict_types=1);

namespace App\Http\Requests\Donations;

use App\Donations\HouseElectionCycle;
use App\Models\Contributor;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Stringable;

/**
 * Recording a contribution, from a contributor already recorded or a new one
 * (D-101).
 *
 * **`max:255` on every text field, and it is there for the log rather than
 * for the column.** Each disclosure is a varchar(255), and a value longer than
 * that reaches the database, is refused as SQLSTATE 22001 and is reported with
 * the statement's bindings -- a street address, an employer and an occupation
 * written into the application log, which deferral 34 leaves without an age
 * bound. Refused here, the value never leaves the request
 * (tests/Campaign/ContributionRecordingTest.php reads the log's bytes).
 *
 * **A contributor chosen makes the four disclosure fields irrelevant.** They
 * describe a new source; when `contributor_id` names one already recorded, the
 * contribution is aggregated under that row and nothing typed beside it is
 * read. Employer and occupation may be blank for a new one: best efforts makes
 * a missing answer lawful, which D-101 accepted reads like a question never
 * asked.
 *
 * **The amount is typed in dollars and stored in cents**, converted from the
 * string so no float ever holds money. **The date must fall in a shipped House
 * cycle** (App\Donations\HouseElectionCycle), because a contribution outside
 * every cycle cannot be aggregated, and not after today.
 *
 * Authority is not asked here. The controller asks the policy, so that the
 * ability checked and the ability performed are the same line of code.
 * Nothing here is legal advice.
 */
class RecordContributionRequest extends FormRequest
{
    /**
     * @return array<string, array<int, Closure|Stringable|ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            'contributor_id' => ['nullable', 'integer', Rule::exists(Contributor::class, 'id')],
            'name' => ['required_without:contributor_id', 'nullable', 'string', 'max:255'],
            'mailing_address' => ['required_without:contributor_id', 'nullable', 'string', 'max:255'],
            'employer' => ['nullable', 'string', 'max:255'],
            'occupation' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'string', $this->dollarsAndCents(...)],
            'received_on' => ['bail', 'required', 'date_format:Y-m-d', 'before_or_equal:today', $this->insideACycle(...)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'mailing_address' => 'mailing address',
            'received_on' => 'date received',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'required_without' => 'The :attribute field is required when no contributor is chosen.',
        ];
    }

    /**
     * Refuse anything but a positive amount in dollars, with at most two
     * digits of cents and at most seven of dollars, which keeps the cents
     * inside the column's integer.
     */
    private function dollarsAndCents(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^\d{1,7}(\.\d{1,2})?$/', $value) !== 1 || self::cents($value) === 0) {
            $fail(__('Write the amount in dollars, like 250 or 250.00, more than zero.'));
        }
    }

    /**
     * Refuse a date no shipped House election cycle includes.
     */
    private function insideACycle(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && HouseElectionCycle::containing($value) === null) {
            $fail(__('No House election cycle this product knows includes that date.'));
        }
    }

    /**
     * The contribution as this form describes it, ready to be assigned.
     *
     * @return array{amount_cents: int, received_on: string}
     */
    public function contribution(): array
    {
        return [
            'amount_cents' => self::cents((string) $this->validated('amount')),
            'received_on' => (string) $this->validated('received_on'),
        ];
    }

    /**
     * The new contributor this form describes, or null when it names one
     * already recorded. A blank employer or occupation is stored as missing.
     *
     * @return array{name: string, mailing_address: string, employer: string|null, occupation: string|null}|null
     */
    public function newContributor(): ?array
    {
        if ($this->validated('contributor_id') !== null) {
            return null;
        }

        return [
            'name' => (string) $this->validated('name'),
            'mailing_address' => (string) $this->validated('mailing_address'),
            'employer' => self::answer($this->validated('employer')),
            'occupation' => self::answer($this->validated('occupation')),
        ];
    }

    private static function answer(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Dollars as typed, `250` or `250.5` or `250.05`, in whole cents.
     */
    private static function cents(string $dollars): int
    {
        [$whole, $fraction] = explode('.', $dollars.'.', 3);

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
