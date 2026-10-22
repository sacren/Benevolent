<?php

declare(strict_types=1);

namespace App\Http\Requests\Donations;

use App\Donations\ReportType;
use App\Models\ReportFiling;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Stringable;

/**
 * Recording a report the campaign filed (D-116).
 *
 * **What cannot have happened is refused**, as for a follow-up request
 * (D-113): a close of books after today, a filing date after today, or a
 * filing date before the close of books it reports. **A close of books already
 * recorded is refused**, because two filings closing on one day would leave it
 * ambiguous which of them a contribution relates to
 * (App\Donations\RecordRetention). The database's unique index refuses it too;
 * refused here, the owner reads why, and where the same report filed
 * again to amend it goes (D-156). The type is one of
 * App\Donations\ReportType's.
 *
 * Authority is asked by the controller, not here. Nothing here is legal
 * advice.
 */
class RecordReportFilingRequest extends FormRequest
{
    /**
     * @return array<string, array<int, Closure|Stringable|ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            'report_type' => ['required', Rule::enum(ReportType::class)],
            'close_of_books' => ['bail', 'required', 'date_format:Y-m-d', 'before_or_equal:today', $this->closeOfBooksIsFree()],
            'filed_on' => ['bail', 'required', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:close_of_books'],
        ];
    }

    /**
     * That no recorded filing holds this close of books.
     */
    protected function closeOfBooksIsFree(): Unique
    {
        return Rule::unique(ReportFiling::class, 'close_of_books');
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'report_type' => 'report type',
            'close_of_books' => 'close of books',
            'filed_on' => 'date filed',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'close_of_books.unique' => 'A filing with this close of books is already recorded. If this is that report filed again to amend it, record it from the list of filings as an amended report.',
        ];
    }

    /**
     * The filing as this form describes it, ready to be assigned.
     *
     * @return array{report_type: ReportType, close_of_books: string, filed_on: string}
     */
    public function reportFiling(): array
    {
        return [
            'report_type' => ReportType::from((string) $this->validated('report_type')),
            'close_of_books' => (string) $this->validated('close_of_books'),
            'filed_on' => (string) $this->validated('filed_on'),
        ];
    }
}
