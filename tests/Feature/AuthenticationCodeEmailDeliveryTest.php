<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Notifications\AuthenticationCodeEmailNotification;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use App\Services\Authentication\Channels\EmailAuthenticationCodeChannel;
use DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Tests\TestCase;

class AuthenticationCodeEmailDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_channel_sends_on_demand_to_normalized_destination(): void
    {
        Notification::fake();

        $user = $this->user();

        app(EmailAuthenticationCodeChannel::class)
            ->deliver(
                $user,
                AuthenticationCode::PURPOSE_REGISTRATION,
                ' User.Email@Example.TEST ',
                '123456'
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
                    ) === 'user.email@example.test';
            }
        );
    }

    public function test_registration_email_contains_code_and_expiry(): void
    {
        $user = $this->user();

        $notification = new AuthenticationCodeEmailNotification(
            AuthenticationCode::PURPOSE_REGISTRATION,
            '654321',
            $user->salon->name,
            10
        );

        $mail = $notification->toMail(
            new AnonymousNotifiable()
        );

        $this->assertSame(
            'Confirmez votre adresse email',
            $mail->subject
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

        $this->assertStringContainsString(
            '654321',
            $content
        );

        $this->assertStringContainsString(
            '10 minutes',
            $content
        );
    }

    public function test_password_reset_email_uses_specific_subject(): void
    {
        $notification = new AuthenticationCodeEmailNotification(
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            '123456',
            'Le Masculin',
            10
        );

        $mail = $notification->toMail(
            new AnonymousNotifiable()
        );

        $this->assertSame(
            'Code de réinitialisation de votre mot de passe',
            $mail->subject
        );
    }

    public function test_email_change_uses_specific_subject(): void
    {
        $notification = new AuthenticationCodeEmailNotification(
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            '123456',
            'Le Masculin',
            10
        );

        $mail = $notification->toMail(
            new AnonymousNotifiable()
        );

        $this->assertSame(
            'Confirmez votre nouvelle adresse email',
            $mail->subject
        );
    }

    public function test_phone_change_is_not_supported_by_email_notification(): void
    {
        $this->expectException(
            DomainException::class
        );

        new AuthenticationCodeEmailNotification(
            AuthenticationCode::PURPOSE_PHONE_CHANGE,
            '123456',
            'Le Masculin',
            10
        );
    }

    public function test_otp_email_notification_is_not_queued(): void
    {
        $this->assertFalse(
            is_a(
                AuthenticationCodeEmailNotification::class,
                ShouldQueue::class,
                true
            )
        );
    }

    public function test_invalid_email_destination_is_rejected_before_notification(): void
    {
        Notification::fake();

        $this->expectException(
            InvalidArgumentException::class
        );

        try {
            app(EmailAuthenticationCodeChannel::class)
                ->deliver(
                    $this->user(),
                    AuthenticationCode::PURPOSE_REGISTRATION,
                    'not-an-email',
                    '123456'
                );
        } finally {
            Notification::assertNothingSent();
        }
    }

    public function test_delivery_service_routes_email_channel(): void
    {
        Notification::fake();

        $user = $this->user();

        app(AuthenticationCodeDeliveryService::class)
            ->deliver(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email,
                '123456'
            );

        Notification::assertSentOnDemand(
            AuthenticationCodeEmailNotification::class
        );
    }


    public function test_email_delivery_does_not_create_database_notification(): void
    {
        Notification::fake();

        $user = $this->user();

        app(EmailAuthenticationCodeChannel::class)
            ->deliver(
                $user,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $user->email,
                '123456'
            );

        Notification::assertSentOnDemand(
            AuthenticationCodeEmailNotification::class,
            fn (
                AuthenticationCodeEmailNotification $notification,
                array $channels
            ): bool => $channels === ['mail']
        );

        $this->assertDatabaseCount(
            'notifications',
            0
        );
    }

    private function user(): User
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Email OTP User',
            'email' => 'email-otp@example.test',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }
}
