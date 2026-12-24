<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\User;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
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
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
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

    /** A suspended account (BE-5.1, decision MOD4). */
    public function suspended(): static
    {
        return $this->state(fn () => [
            'suspended_at' => now(),
        ]);
    }

    /** A user with the `admin` role (BE-5.1, decision MOD3). */
    public function admin(): static
    {
        return $this->state(fn () => [
            'role' => UserRole::ADMIN->value,
        ]);
    }

    /**
     * A user who has filled in every required profile field (config profile.required_fields),
     * including an NID stored the real way (encrypted + hash + last 4).
     */
    public function completeProfile(?string $nid = null): static
    {
        return $this->state(fn () => [
            'phone' => '+8801'.fake()->unique()->numerify('7########'),
            'division' => 'Dhaka',
            'district' => 'Gazipur',
            'upazila' => 'Kaliakair',
            'address_line' => fake()->streetAddress(),
        ])->afterMaking(function (User $user) use ($nid) {
            $user->setNid($nid ?? fake()->unique()->numerify('##########'));
        });
    }
}
