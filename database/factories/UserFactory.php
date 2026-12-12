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
                    $existingMaster = $masterMobile !== ''
                        ? User::query()->where('mobile', $masterMobile)->first()
                        : null;

                    if ($masterMobile === '' || ($existingMaster && $existingMaster->role !== User::ROLE_ADMIN)) {
                        $requestedMobile = $attributes['mobile'] ?? null;
                        $candidate = is_string($requestedMobile) && trim($requestedMobile) !== ''
                            ? trim($requestedMobile)
                            : '09'.fake()->unique()->numerify('#########');
                        if (User::query()->where('mobile', $candidate)->exists()) {
                            $candidate = '09'.fake()->unique()->numerify('#########');
                        }
                        config(['farast_admin.master_admin_mobile' => $candidate]);

                        return $candidate;
                    }

                    if ($existingMaster === null) {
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
