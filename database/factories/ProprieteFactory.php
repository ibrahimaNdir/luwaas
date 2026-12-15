<?php

namespace Database\Factories;

use App\Models\Commune;
use App\Models\Departement;
use App\Models\Proprietaire;
use App\Models\Propriete;
use App\Models\Region;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Propriete>
 */
class ProprieteFactory extends Factory
{
    protected $model = Propriete::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'proprietaire_id' => Proprietaire::factory(),
            'titre' => fake()->words(2, true),
            'type' => fake()->randomElement(['maison', 'villa', 'immeuble', 'appartement', 'local_commercial', 'bureau', 'magasin']),
            'adresse' => fake()->address(),
            'description' => fake()->paragraph(),
            'latitude' => fake()->latitude(-14.8, -14.6),
            'longitude' => fake()->longitude(-17.5, -17.3),
            'region_id' => Region::factory(),
            'departement_id' => Departement::factory(),
            'commune_id' => Commune::factory(),
        ];
    }
}
