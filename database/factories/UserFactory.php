<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nik' => fake()->unique()->numerify('##########'),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'role' => null,
            'is_active' => true,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function driver(): static
    {
        return $this->state(fn (array $attributes): array => ['role' => 'driver']);
    }

    public function passenger(): static
    {
        return $this->state(fn (array $attributes): array => ['role' => 'user']);
    }

    public function ga(): static
    {
        return $this->state(fn (array $attributes): array => ['role' => 'ga']);
    }

    public function it(): static
    {
        return $this->state(fn (array $attributes): array => ['role' => 'it']);
    }

    public function setupAdmin(): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => 'it',
            'is_active' => true,
            'is_setup_admin' => true,
        ]);
    }

    public function security(): static
    {
        return $this->state(fn (array $attributes): array => ['role' => 'security']);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['is_active' => false]);
    }
}
