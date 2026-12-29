<?php

namespace Database\Factories;

use App\Models\ItemType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ItemType>
 */
class ItemTypeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->words(3, true);

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'group' => 'other',
            'icon' => 'fa-box',
            'length_in' => 24,
            'width_in' => 18,
            'height_in' => 18,
            'weight_lb' => 40,
            'price_usd' => 80,
            'typical_value_usd' => 100,
            'duty_percent' => 20,
        ];
    }

    public function vehicle(): static
    {
        return $this->state([
            'group' => 'vehicles',
            'is_vehicle' => true,
            'length_in' => 183,
            'width_in' => 71,
            'height_in' => 57,
            'weight_lb' => 3100,
            'price_usd' => 1500,
            'typical_value_usd' => 9000,
            'duty_percent' => 10,
        ]);
    }

    public function fee(): static
    {
        return $this->state([
            'is_goods' => false,
            'length_in' => null,
            'width_in' => null,
            'height_in' => null,
            'weight_lb' => null,
            'price_usd' => null,
            'typical_value_usd' => null,
            'duty_percent' => 0,
            'show_on_website' => false,
        ]);
    }
}
