<?php

namespace Database\Factories;

use App\Models\Departement;
use App\Models\Region;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Departement>
 */
class DepartementFactory extends Factory
{
    protected $model = Departement::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nom' => fake()->unique()->city(),
            'code' => strtoupper(fake()->unique()->bothify('??##')),
            'region_id' => Region::factory(),
        ];
    }
}
