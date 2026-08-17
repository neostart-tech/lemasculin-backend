<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthenticationCodeSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_authentication_code_schema_exists(): void
    {
        $this->assertTrue(
            Schema::hasTable('authentication_codes')
        );

        foreach (
            [
                'salon_id',
                'user_id',
                'channel',
                'purpose',
                'destination',
                'code_hash',
                'attempts',
                'max_attempts',
                'resend_count',
                'expires_at',
                'consumed_at',
            ] as $column
        ) {
            $this->assertTrue(
                Schema::hasColumn(
                    'authentication_codes',
                    $column
                ),
                "Missing authentication_codes.{$column}"
            );
        }
    }

    public function test_sensitive_authentication_code_fields_are_hidden(): void
    {
        $user = $this->user();

        $code = AuthenticationCode::query()->create([
            'salon_id' => $user->salon_id,
            'user_id' => $user->id,
            'channel' => AuthenticationCode::CHANNEL_EMAIL,
            'purpose' => AuthenticationCode::PURPOSE_REGISTRATION,
            'destination' => 'hidden@example.test',
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
        ]);

        $payload = $code->toArray();

        $this->assertArrayNotHasKey(
            'salon_id',
            $payload
        );

        $this->assertArrayNotHasKey(
            'user_id',
            $payload
        );

        $this->assertArrayNotHasKey(
            'destination',
            $payload
        );

        $this->assertArrayNotHasKey(
            'code_hash',
            $payload
        );
    }

    public function test_deleting_user_cascades_authentication_codes(): void
    {
        $user = $this->user();

        $code = AuthenticationCode::query()->create([
            'salon_id' => $user->salon_id,
            'user_id' => $user->id,
            'channel' => AuthenticationCode::CHANNEL_EMAIL,
            'purpose' => AuthenticationCode::PURPOSE_PASSWORD_RESET,
            'destination' => 'cascade@example.test',
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
        ]);

        $id = $code->id;

        $user->delete();

        $this->assertDatabaseMissing(
            'authentication_codes',
            ['id' => $id]
        );
    }

    public function test_deleting_salon_cascades_authentication_codes(): void
    {
        $user = $this->user();
        $salon = $user->salon;

        $code = AuthenticationCode::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user->id,
            'channel' => AuthenticationCode::CHANNEL_EMAIL,
            'purpose' => AuthenticationCode::PURPOSE_PASSWORD_RESET,
            'destination' => 'salon-cascade@example.test',
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
        ]);

        $id = $code->id;

        $salon->delete();

        $this->assertDatabaseMissing(
            'authentication_codes',
            ['id' => $id]
        );
    }

    private function user(): User
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Authentication Code User',
            'email' => 'auth-code@example.test',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }
}
