<?php

namespace Database\Factories;

use App\Models\Business;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class BusinessFactory extends Factory
{
    protected $model = Business::class;

    public function definition(): array
    {
        // Faker is intentionally not a dependency of this project — keep factories
        // dependency-free with native helpers.
        $name = 'Test Business ' . Str::upper(Str::random(5));

        return [
            'name'      => $name,
            'slug'      => Str::slug($name) . '-' . Str::upper(Str::random(4)),
            'settings'  => [],
            'is_active' => true,
        ];
    }
}
