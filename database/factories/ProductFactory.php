<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Product;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'owner_id' => static function (array $attributes): string {
                return Store::findOrFail($attributes['store_id'])->owner_id;
            },
            'name' => fake()->unique()->words(2, true),
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 5,
        ];
    }
}
