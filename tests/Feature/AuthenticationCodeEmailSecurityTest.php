<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Notifications\AuthenticationCodeEmailNotification;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use App\Services\Authentication\Channels\EmailAuthenticationCodeChannel;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

class AuthenticationCodeEmailSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_change_can_target_new_address_without_mutating_user_identity(): void
    {
        Notification::fake();

        $user = $this->user(
            'current-address@example.test'
        );

        app(EmailAuthenticationCodeChannel::class)
            ->deliver(
                $user,
                AuthenticationCode::PURPOSE_EMAIL_CHANGE,
                'new-address@example.test',
                '123456'
            );

        $this->assertSame(
            'current-address@example.test',
            $user->fresh()->email
        );

        Notification::assertSentOnDemand(
            AuthenticationCodeEmailNotification::class,
            function (
                AuthenticationCodeEmailNotification $notification,
                array $channels,
                AnonymousNotifiable $notifiable
            ): bool {
                return $channels === ['mail']
                    && (
                        $notifiable->routes['mail']
                        ?? null
                    ) === 'new-address@example.test';
            }
        );
    }

    public function test_unpersisted_user_is_rejected_before_notification(): void
    {
        Notification::fake();

        $user = new User([
            'salon_id' => $this->salon()->id,
            'name' => 'Unpersisted Email User',
            'email' => 'unpersisted@example.test',
        ]);

        $this->expectException(
            InvalidArgumentException::class
        );

        try {
            app(EmailAuthenticationCodeChannel::class)
                ->deliver(
                    $user,
                    AuthenticationCode::PURPOSE_REGISTRATION,
                    'unpersisted@example.test',
                    '123456'
                );
        } finally {
            Notification::assertNothingSent();
        }
    }

    public function test_unknown_delivery_channel_is_rejected_without_notification(): void
    {
        Notification::fake();

        $this->expectException(
            DomainException::class
        );

        try {
            app(AuthenticationCodeDeliveryService::class)
                ->deliver(
                    $this->user(),
                    'sms',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET,
                    '+22890112233',
                    '123456'
                );
        } finally {
            Notification::assertNothingSent();
        }
    }

    public function test_email_notification_rejects_non_numeric_code(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        new AuthenticationCodeEmailNotification(
            AuthenticationCode::PURPOSE_REGISTRATION,
            '<script>alert(1)</script>',
            'Le Masculin',
            10
        );
    }

    public function test_email_notification_rejects_code_outside_supported_length(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        new AuthenticationCodeEmailNotification(
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            '1234567890',
            'Le Masculin',
            10
        );
    }

    public function test_delivery_never_queues_job_or_creates_database_notification(): void
    {
        Notification::fake();
        Queue::fake();

        app(EmailAuthenticationCodeChannel::class)
            ->deliver(
                $this->user(),
                AuthenticationCode::PURPOSE_REGISTRATION,
                'delivery-security@example.test',
                '123456'
            );

        Queue::assertNothingPushed();

        $this->assertDatabaseCount(
            'notifications',
            0
        );
    }

    public function test_email_uses_current_salon_name_as_salutation(): void
    {
        $user = $this->user();

        $notification = new AuthenticationCodeEmailNotification(
            AuthenticationCode::PURPOSE_REGISTRATION,
            '123456',
            $user->salon->name,
            10
        );

        $mail = $notification->toMail(
            new AnonymousNotifiable()
        );

        $this->assertSame(
            $user->salon->name,
            $mail->salutation
        );
    }

    public function test_delivery_clamps_expiry_to_at_least_one_minute(): void
    {
        Notification::fake();

        config([
            'account_verification.expires_minutes' => 0,
        ]);

        app(EmailAuthenticationCodeChannel::class)
            ->deliver(
                $this->user(),
                AuthenticationCode::PURPOSE_REGISTRATION,
                'expiry@example.test',
                '123456'
            );

        Notification::assertSentOnDemand(
            AuthenticationCodeEmailNotification::class,
            function (
                AuthenticationCodeEmailNotification $notification
            ): bool {
                $mail = $notification->toMail(
                    new AnonymousNotifiable()
                );

                $content = implode(
                    ' ',
                    array_map(
                        static fn ($line): string =>
                            is_string($line)
                                ? $line
                                : json_encode($line),
                        $mail->introLines
                    )
                );

                return str_contains(
                    $content,
                    '1 minute.'
                );
            }
        );
    }

    private function user(
        string $email = 'email-security@example.test'
    ): User {
        $salon = $this->salon();

        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Email Security User',
            'email' => $email,
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }

    private function salon(): Salon
    {
        return Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();
    }
}
