<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationCodeResendAdversarialTest extends TestCase
{
    use RefreshDatabase;

    private AuthenticationCodeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(
            AuthenticationCodeService::class
        );

        config([
            'account_verification.code_length' => 6,
            'account_verification.expires_minutes' => 10,
            'account_verification.max_attempts' => 5,
            'account_verification.resend_cooldown_seconds' => 60,
            'account_verification.max_resends' => 5,
        ]);
    }

    public function test_changing_destination_cannot_bypass_resend_cooldown(): void
    {
        $user = $this->user();

        $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'first-change@example.test'
        );

        $this->expectException(
            DomainException::class
        );

        $this->service->resend(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'second-change@example.test'
        );
    }

    public function test_changing_destination_cannot_reset_resend_limit(): void
    {
        config([
            'account_verification.resend_cooldown_seconds' => 0,
            'account_verification.max_resends' => 1,
        ]);

        $user = $this->user();

        $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'first-change@example.test'
        );

        $this->service->resend(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'first-change@example.test'
        );

        $this->expectException(
            DomainException::class
        );

        $this->service->resend(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'second-change@example.test'
        );
    }

    public function test_resend_keeps_same_destination_and_increments_counter(): void
    {
        config([
            'account_verification.resend_cooldown_seconds' => 0,
        ]);

        $user = $this->user();

        $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_PHONE_CHANGE,
            '+228 90 11 22 33'
        );

        $this->service->resend(
            $user,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_PHONE_CHANGE,
            '00228 90 11 22 33'
        );

        $records = AuthenticationCode::query()
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $records);

        $this->assertNotNull(
            $records[0]->consumed_at
        );

        $this->assertSame(
            '+22890112233',
            $records[1]->destination
        );

        $this->assertSame(
            1,
            $records[1]->resend_count
        );

        $this->assertNull(
            $records[1]->consumed_at
        );
    }

    public function test_new_issue_can_intentionally_start_new_destination_flow(): void
    {
        config([
            'account_verification.resend_cooldown_seconds' => 0,
        ]);

        $user = $this->user();

        $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'first-change@example.test'
        );

        $this->service->resend(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'first-change@example.test'
        );

        $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'second-change@example.test'
        );

        $records = AuthenticationCode::query()
            ->orderBy('id')
            ->get();

        $this->assertCount(3, $records);

        $this->assertNotNull(
            $records[0]->consumed_at
        );

        $this->assertNotNull(
            $records[1]->consumed_at
        );

        $this->assertSame(
            'second-change@example.test',
            $records[2]->destination
        );

        $this->assertSame(
            0,
            $records[2]->resend_count
        );

        $this->assertNull(
            $records[2]->consumed_at
        );

        $this->assertSame(
            1,
            AuthenticationCode::query()
                ->whereNull('consumed_at')
                ->count()
        );
    }

    private function user(): User
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Authentication Code Resend User',
            'email' => 'resend-security@example.test',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }
}
