<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        // Faker is intentionally not a dependency — use native unique values.
        return [
            'name'        => 'Test User ' . Str::upper(Str::random(4)),
            'email'       => 'user_' . Str::lower(Str::random(16)) . '@example.test',
            'password'    => Hash::make('password'),
            'business_id' => null,
            'role'        => 'admin',
        ];
    }

    public function superadmin(): static
    {
        return $this->state(['role' => 'superadmin']);
    }
}
