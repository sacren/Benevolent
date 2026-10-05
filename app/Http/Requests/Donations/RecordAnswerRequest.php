<?php

declare(strict_types=1);

namespace App\Http\Requests\Donations;

use App\Models\Contributor;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Recording what a donor answered when asked for a missing occupation or
 * employer (D-121).
 *
 * **It records what came** (D-124): one field, both, or a refusal, which
 * supplies nothing. An answer that says none of these is refused, and so is a
 * refusal beside a disclosure, because one of the two did not happen.
 *
 * **Only a field the contributor row itself lacks can be answered** (D-126).
 * A field given when they were recorded is refused by name rather than
 * dropped, so nothing an owner typed disappears without a word. A field an
 * earlier answer supplied may be answered again: the later one stands (D-123).
 *
 * **The day it arrived cannot be after today, nor before the donor's first
 * contribution**, which is what an answer to a follow-up comes after.
 *
 * **Both disclosures are refused here before the database can refuse them**,
 * for RecordContributionRequest's reason: a refused statement is logged with
 * its bindings. A value longer than the column, one holding a control
 * character (PostgreSQL takes no null byte) and one that is not UTF-8 are the
 * three it would refuse; the pattern's `u` fails on the last. Authority is
 * asked by the controller, not here. Nothing here is legal advice.
 */
class RecordAnswerRequest extends FormRequest
{
    /**
     * @return array<string, array<int, Closure|ValidationRule|string>>
     */
    public function rules(): array
    {
        $disclosure = ['bail', 'nullable', 'string', 'regex:/^\P{Cc}*$/u', 'max:255'];

        return [
            'received_on' => ['bail', 'required', 'date_format:Y-m-d', 'before_or_equal:today', $this->notBeforeTheFirstContribution(...)],
            'declined' => ['nullable', 'boolean'],
            'occupation' => $disclosure,
            'employer' => $disclosure,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'received_on' => 'date received',
        ];
    }

    /**
     * Refuse an answer to a question not open, or one that contradicts itself.
     *
     * @return array<int, Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $missing = $this->contributor()->missingDisclosures();

                if ($missing === []) {
                    $validator->errors()->add('contributor', __('This contributor gave both occupation and employer when they were recorded, so there is nothing to answer.'));

                    return;
                }

                $supplied = array_values(array_filter(Contributor::DISCLOSURES, fn (string $field): bool => $this->input($field) !== null));

                foreach (array_diff($supplied, $missing) as $field) {
                    $validator->errors()->add($field, __('The :attribute was given when this contributor was recorded, and an answer does not change it.', ['attribute' => $field]));
                }

                if ($this->boolean('declined') && $supplied !== []) {
                    $validator->errors()->add('declined', __('A refusal supplies nothing. Record what the donor gave and what they declined as two answers.'));
                }

                if (! $this->boolean('declined') && $supplied === []) {
                    $validator->errors()->add($missing[0], __('Write what the donor gave, or record that they declined.'));
                }
            },
        ];
    }

    /**
     * Refuse an answer dated before the donor first gave.
     */
    private function notBeforeTheFirstContribution(string $attribute, mixed $value, Closure $fail): void
    {
        $first = $this->contributor()->firstReceivedOn();

        if (is_string($value) && $first !== null && $value < $first) {
            $fail(__('The date received must be on or after the donor\'s first contribution, :date.', ['date' => $first]));
        }
    }

    /**
     * The contributor the route names.
     */
    public function contributor(): Contributor
    {
        $contributor = $this->route('contributor');

        assert($contributor instanceof Contributor);

        return $contributor;
    }

    /**
     * The answer as this form describes it, ready to be assigned.
     *
     * @return array{received_on: string, declined: bool, occupation: string|null, employer: string|null}
     */
    public function answer(): array
    {
        $occupation = $this->validated('occupation');
        $employer = $this->validated('employer');

        return [
            'received_on' => (string) $this->validated('received_on'),
            'declined' => $this->boolean('declined'),
            'occupation' => is_string($occupation) ? $occupation : null,
            'employer' => is_string($employer) ? $employer : null,
        ];
    }
}
