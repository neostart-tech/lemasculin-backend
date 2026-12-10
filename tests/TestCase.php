<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    protected function makeUser(string $role = 'admin', array $attrs = []): User
    {
        static $n = 0;
        $n++;

        return User::create(array_merge([
            'name' => ucfirst($role)." {$n}", 'email' => "{$role}{$n}@test.tg", 'phone' => '9000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'password' => 'password123', 'role' => $role, 'active' => true,
        ], $attrs));
    }

    protected function as(string $role = 'admin', array $attrs = []): static
    {
        Sanctum::actingAs($this->makeUser($role, $attrs));

        return $this;
    }
}
