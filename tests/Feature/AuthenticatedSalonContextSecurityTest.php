<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\User;
use App\Services\CurrentSalon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class AuthenticatedSalonContextSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_is_accepted_when_request_salon_matches(): void
    {
        $salon = $this->salon(
            'matching-salon'
        );

        $user = $this->user(
            $salon,
            'matching@example.test'
        );

        $request = $this->requestFor(
            $user,
            $salon
        );

        $currentSalon = new CurrentSalon();
        $currentSalon->set($salon);

        $resolved = $currentSalon->forRequest(
            $request
        );

        $this->assertSame(
            $salon->id,
            $resolved->id
        );
    }

    public function test_authenticated_user_remains_anchored_to_own_salon_when_request_salon_differs(): void
    {
        $userSalon = $this->salon(
            'user-salon'
        );

        $requestSalon = $this->salon(
            'request-salon'
        );

        $user = $this->user(
            $userSalon,
            'cross-context@example.test'
        );

        $request = $this->requestFor(
            $user,
            $requestSalon
        );

        $currentSalon = new CurrentSalon();
        $currentSalon->set($requestSalon);

        $resolved = $currentSalon->forRequest(
            $request
        );

        $this->assertSame(
            $userSalon->id,
            $resolved->id
        );

        $this->assertSame(
            $userSalon->id,
            $currentSalon->id()
        );

        $this->assertSame(
            $userSalon->id,
            $request->attributes->get('salon_id')
        );
    }

    public function test_unauthenticated_request_keeps_resolved_salon(): void
    {
        $salon = $this->salon(
            'public-context-salon'
        );

        $request = Request::create(
            '/api/public/test',
            'GET'
        );

        $request->attributes->set(
            'salon',
            $salon
        );

        $request->attributes->set(
            'salon_id',
            $salon->id
        );

        $currentSalon = new CurrentSalon();
        $currentSalon->set($salon);

        $resolved = $currentSalon->forRequest(
            $request
        );

        $this->assertSame(
            $salon->id,
            $resolved->id
        );
    }

    private function requestFor(
        User $user,
        Salon $salon
    ): Request {
        $request = Request::create(
            '/api/protected/test',
            'GET'
        );

        $request->setUserResolver(
            static fn (): User => $user
        );

        $request->attributes->set(
            'salon',
            $salon
        );

        $request->attributes->set(
            'salon_id',
            $salon->id
        );

        return $request;
    }

    private function salon(
        string $slug
    ): Salon {
        return Salon::query()->create([
            'name' => $slug,
            'slug' => $slug,
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);
    }

    private function user(
        Salon $salon,
        string $email
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Authenticated Salon User',
            'email' => $email,
            'email_verified_at' => now(),
            'phone' => null,
            'password' => 'authenticated-salon-test-password',
            'role' => 'client',
            'active' => true,
        ]);
    }
}
