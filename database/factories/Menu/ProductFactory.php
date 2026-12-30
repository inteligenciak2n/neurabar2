<?php

namespace Database\Factories\Menu;

use App\Models\Menu\Category;
use App\Models\Menu\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'name' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'removable_ingredients' => [],
            'servings' => 1,
            'price' => fake()->randomFloat(2, 5, 150),
            'active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['active' => false]);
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
