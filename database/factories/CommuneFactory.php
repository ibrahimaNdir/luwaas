<?php

namespace Database\Factories;

use App\Models\Commune;
use App\Models\Departement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Commune>
 */
class CommuneFactory extends Factory
{
    protected $model = Commune::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nom' => fake()->unique()->city(),
            'code' => strtoupper(fake()->unique()->bothify('??###')),
            'departement_id' => Departement::factory(),
        ];
    }
}
