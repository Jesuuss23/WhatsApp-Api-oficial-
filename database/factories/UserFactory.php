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
        $state = ['rol_id' => fn () => \App\Models\Role::firstOrCreate(['nombre' => $nombre])->id];

        // Los roles que exigen segundo factor ya lo traen configurado; para
        // probar la activación se usa ->withoutTwoFactor().
        if ($nombre === config('permissions.super_role') || in_array($nombre, (array) config('security.two_factor_roles'), true)) {
            $state += [
                'two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
                'two_factor_recovery_codes' => ['AAAAA-BBBBB', 'CCCCC-DDDDD'],
                'two_factor_confirmed_at' => now(),
            ];
        }

        return $this->state(fn () => $state);
    }

    public function withoutTwoFactor(): static
    {
        return $this->state(fn () => ['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
    }

    /** Superadministrador: acceso total. */
    public function admin(): static
    {
        return $this->role('Superadministrador');
    }

    /** Administrador: gestión diaria, sin accesos críticos. */
    public function administrator(): static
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
