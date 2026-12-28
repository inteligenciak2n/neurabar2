<?php

namespace Database\Factories\Menu;

use App\Models\Menu\Combo;
use App\Models\Tenant\Venue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Combo>
 */
class ComboFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'name' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'price' => fake()->randomFloat(2, 20, 200),
            'active' => true,
        ];
    }

    public function comDadosFiscais(): static
    {
        return $this->state([
            'ncm' => '21069090',
            'cfop' => '5102',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => '102',
            'perfil_tributario' => 'padrao',
            'gtin' => null,
        ]);
    }
}
