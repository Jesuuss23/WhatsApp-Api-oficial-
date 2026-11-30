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
        $nombre = fake()->firstName();
        $apellido = fake()->lastName();

        return [
            'name' => $nombre.' '.$apellido,
            'nombre' => $nombre,
            'apellido' => $apellido,
            'activo' => true,
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Asigna un rol por nombre (lo crea si no existe).
     */
    public function role(string $nombre): static
    {
        return $this->state(fn () => [
            'rol_id' => \App\Models\Role::firstOrCreate(['nombre' => $nombre])->id,
        ]);
    }

    public function admin(): static
    {
        return $this->role('Administrador');
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['activo' => false]);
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
}
