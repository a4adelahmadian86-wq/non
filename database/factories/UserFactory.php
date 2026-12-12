<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class UserFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'mobile' => function (array $attributes): string {
                if (($attributes['role'] ?? User::ROLE_EMPLOYEE) === User::ROLE_ADMIN) {
                    $masterMobile = trim((string) config('farast_admin.master_admin_mobile', ''));
                    if ($masterMobile !== '' && ! User::query()->where('mobile', $masterMobile)->exists()) {
                        return $masterMobile;
                    }
                }

                return '09'.fake()->unique()->numerify('#########');
            },
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
            'role' => User::ROLE_EMPLOYEE,
            'is_verified' => true,
            'is_blocked' => false,
        ];
    }
}
