<?php

namespace Database\Factories\Settings;

use App\Models\Settings\CoverChargeOption;
use App\Models\Tenant\Venue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CoverChargeOption>
 */
class CoverChargeOptionFactory extends Factory
{
    protected $model = CoverChargeOption::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'name' => fake()->words(2, true),
            'amount' => fake()->randomFloat(2, 0, 80),
            'sort_order' => 0,
        ];
    }
}
