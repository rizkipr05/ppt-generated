<?php

namespace Database\Factories;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'role_id' => Role::query()->where('name', Role::DOKTER)->value('id') ?? 2,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '0812' . fake()->numerify('########'),
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    public function admin(): static
    {
        return $this->state(fn () => [
            'role_id' => Role::query()->where('name', Role::ADMIN)->value('id') ?? 1,
        ]);
    }

    public function doctor(): static
    {
        return $this->state(fn () => [
            'role_id' => Role::query()->where('name', Role::DOKTER)->value('id') ?? 2,
        ]);
    }
}
