<?php

declare(strict_types=1);

namespace App\Http\Requests\Donations;

use App\Donations\FollowUpMethod;
use App\Models\Contribution;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Stringable;

/**
 * Recording a best-efforts follow-up request made for a contribution (D-113).
 *
 * **What cannot have happened is refused; what happened late is kept.** A
 * request dated before the contribution was received, or after today, cannot
 * be true. A request after the thirtieth day, or a mailed one without its
 * envelope, did happen, so it is recorded and App\Donations\BestEffortsFollowUp
 * shows it as not meeting the rule.
 *
 * **The memorandum is required for a telephone request** (*"Requests made by
 * telephone must be documented in a memorandum"*) and optional otherwise. Its
 * column is text, so no length reaches the database's refusal; the 2,000
 * characters are the form's own bound on free text about a person.
 * **The envelope is read for a mailed request only**, in followUpRequest() and
 * nowhere else: an unticked box sends nothing, so a mailed request without one
 * is stored as `false`, and any other method stores null whatever was sent. A
 * blank memorandum arrives as null, because the framework's TrimStrings and
 * ConvertEmptyStringsToNull middleware run first.
 *
 * **A contribution that owes no follow-up is refused**, by the question
 * Contribution::owesFollowUp() asks, which the list asks too: the House
 * election cycle's total, not the calendar year's (D-122). Authority is asked
 * by the controller, not here. Nothing here is legal advice.
 */
class RecordFollowUpRequest extends FormRequest
{
    public const int MEMO_MAX = 2000;

    /**
     * @return array<string, array<int, Closure|Stringable|ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            'requested_on' => ['bail', 'required', 'date_format:Y-m-d', 'before_or_equal:today', $this->notBeforeReceipt(...)],
            'method' => ['required', Rule::enum(FollowUpMethod::class)],
            'memo' => ['required_if:method,'.FollowUpMethod::Telephone->value, 'nullable', 'string', 'max:'.self::MEMO_MAX],
            'envelope_enclosed' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'requested_on' => 'date requested',
            'memo' => 'memorandum',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'memo.required_if' => 'A request made by telephone must be documented in a memorandum.',
        ];
    }

    /**
     * Refuse a follow-up for a contribution that owes none.
     *
     * @return array<int, Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->contribution()->owesFollowUp()) {
                    $validator->errors()->add('contribution', __('This contribution owes no follow-up request: its contributor\'s total for the House election cycle is not over $200, or they gave both occupation and employer.'));
                }
            },
        ];
    }

    /**
     * Refuse a request dated before the contribution was received.
     */
    private function notBeforeReceipt(string $attribute, mixed $value, Closure $fail): void
    {
        $receivedOn = $this->contribution()->received_on->format('Y-m-d');

        if (is_string($value) && $value < $receivedOn) {
            $fail(__('The date requested must be on or after the date the contribution was received, :date.', ['date' => $receivedOn]));
        }
    }

    /**
     * The contribution the route names.
     */
    public function contribution(): Contribution
    {
        $contribution = $this->route('contribution');

        assert($contribution instanceof Contribution);

        return $contribution;
    }

    /**
     * The request as this form describes it, ready to be assigned.
     *
     * @return array{requested_on: string, method: FollowUpMethod, envelope_enclosed: bool|null, memo: string|null}
     */
    public function followUpRequest(): array
    {
        $method = FollowUpMethod::from((string) $this->validated('method'));
        $memo = $this->validated('memo');

        return [
            'requested_on' => (string) $this->validated('requested_on'),
            'method' => $method,
            'envelope_enclosed' => $method === FollowUpMethod::Mail ? $this->boolean('envelope_enclosed') : null,
            'memo' => is_string($memo) ? $memo : null,
        ];
    }
}
