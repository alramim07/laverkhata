<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Owner;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Store>
 */
class StoreFactory extends Factory
{
    protected $model = Store::class;

    public function definition(): array
    {
        return [
            'owner_id' => Owner::factory(),
            'name' => fake()->company().' Mobile',
            'slug' => fake()->unique()->slug(2),
            'status' => 'active',
        ];
    }
}
