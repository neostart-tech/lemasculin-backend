<?php

namespace Tests\Feature;

use App\Models\Salon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AuthenticationRecoveryRateLimitRotationTest extends TestCase
{
    use RefreshDatabase;

    private const IP = '198.51.100.77';

    public function test_identity_rotation_cannot_bypass_recovery_limit(): void
    {
        $salon = $this->defaultSalon();

        $key = implode('|', [
            $salon->slug,
            self::IP,
            'recovery',
        ]);

        RateLimiter::clear($key);

        foreach (range(1, 5) as $index) {
            $this
                ->request(
                    $salon,
                    "unknown-{$index}@example.test"
                )
                ->assertOk();
        }

        $this
            ->request(
                $salon,
                'unknown-6@example.test'
            )
            ->assertStatus(429);
    }

    private function request(
        Salon $salon,
        string $email
    ) {
        return $this
            ->withServerVariables([
                'REMOTE_ADDR' => self::IP,
            ])
            ->withHeader(
                'X-Salon-Slug',
                $salon->slug
            )
            ->postJson(
                '/api/auth/forgot-password',
                [
                    'email' => $email,
                ]
            );
    }

    private function defaultSalon(): Salon
    {
        return Salon::query()->updateOrCreate(
            [
                'slug' => 'le-masculin',
            ],
            [
                'name' => 'Le Masculin',
                'domain' => null,
                'is_default' => true,
                'is_active' => true,
                'settings' => [
                    'timezone' => 'Africa/Lome',
                ],
            ]
        );
    }
}
