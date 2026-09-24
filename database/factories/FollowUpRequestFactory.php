<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Donations\FollowUpMethod;
use App\Models\Contribution;
use App\Models\FollowUpRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FollowUpRequest>
 */
class FollowUpRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * An email request with no memorandum, dated on its contribution's day of
     * receipt, so a test that cares about the date, the method or the memo
     * states its own.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contribution_id' => Contribution::factory(),
            'requested_on' => fn (array $attributes): string => Contribution::query()
                ->whereKey($attributes['contribution_id'])
                ->sole()
                ->received_on
                ->format('Y-m-d'),
            'method' => FollowUpMethod::Email,
            'envelope_enclosed' => null,
            'memo' => null,
        ];
    }
}
