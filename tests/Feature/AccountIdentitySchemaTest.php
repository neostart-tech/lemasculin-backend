<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AccountIdentitySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_identity_columns_exist(): void
    {
        foreach (
            [
                'email_normalized',
                'phone',
                'phone_normalized',
                'phone_verified_at',
            ] as $column
        ) {
            $this->assertTrue(
                Schema::hasColumn('users', $column)
            );
        }
    }

    public function test_email_only_user_is_normalized(): void
    {
        $user = User::query()->create([
            'salon_id' => $this->salon()->id,
            'name' => 'Email Only',
            'email' => ' Email.Only@Example.TEST ',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ])->fresh();

        $this->assertSame(
            'email.only@example.test',
            $user->email
        );

        $this->assertSame(
            'email.only@example.test',
            $user->getRawOriginal('email_normalized')
        );

        $this->assertNull($user->phone);
    }

    public function test_phone_only_user_is_allowed_and_normalized(): void
    {
        $user = User::query()->create([
            'salon_id' => $this->salon()->id,
            'name' => 'Phone Only',
            'email' => null,
            'phone' => '+228 (90) 11-22-33',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ])->fresh();

        $this->assertNull($user->email);

        $this->assertSame(
            '+22890112233',
            $user->getRawOriginal('phone_normalized')
        );
    }

    public function test_email_and_phone_user_is_allowed(): void
    {
        $user = User::query()->create([
            'salon_id' => $this->salon()->id,
            'name' => 'Dual Identity',
            'email' => 'dual@example.test',
            'phone' => '00228 91 11 22 33',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ])->fresh();

        $this->assertSame(
            'dual@example.test',
            $user->getRawOriginal('email_normalized')
        );

        $this->assertSame(
            '+22891112233',
            $user->getRawOriginal('phone_normalized')
        );
    }

    public function test_user_without_any_identity_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        User::query()->create([
            'salon_id' => $this->salon()->id,
            'name' => 'No Identity',
            'email' => null,
            'phone' => null,
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }

    public function test_same_email_is_allowed_in_two_salons(): void
    {
        foreach (
            [
                $this->salon(),
                $this->secondSalon(),
            ] as $salon
        ) {
            User::query()->create([
                'salon_id' => $salon->id,
                'name' => 'Shared Email',
                'email' => 'shared@example.test',
                'password' => Hash::make('identity-password'),
                'role' => 'client',
                'active' => true,
            ]);
        }

        $this->assertSame(
            2,
            User::query()
                ->where(
                    'email_normalized',
                    'shared@example.test'
                )
                ->count()
        );
    }

    public function test_same_normalized_email_is_rejected_in_one_salon(): void
    {
        $salon = $this->salon();

        User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'First Email',
            'email' => 'duplicate@example.test',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $this->expectException(QueryException::class);

        User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Second Email',
            'email' => ' DUPLICATE@EXAMPLE.TEST ',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }

    public function test_same_phone_is_allowed_in_two_salons(): void
    {
        User::query()->create([
            'salon_id' => $this->salon()->id,
            'name' => 'Phone Salon One',
            'email' => null,
            'phone' => '+228 92 11 22 33',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        User::query()->create([
            'salon_id' => $this->secondSalon()->id,
            'name' => 'Phone Salon Two',
            'email' => null,
            'phone' => '+228-92-11-22-33',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $this->assertSame(
            2,
            User::query()
                ->where(
                    'phone_normalized',
                    '+22892112233'
                )
                ->count()
        );
    }

    public function test_same_normalized_phone_is_rejected_in_one_salon(): void
    {
        $salon = $this->salon();

        User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'First Phone',
            'email' => null,
            'phone' => '+228 93 11 22 33',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $this->expectException(QueryException::class);

        User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Second Phone',
            'email' => null,
            'phone' => '00228 93 11 22 33',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }

    public function test_internal_normalized_fields_are_hidden(): void
    {
        $payload = User::query()->create([
            'salon_id' => $this->salon()->id,
            'name' => 'Hidden Fields',
            'email' => 'hidden@example.test',
            'phone' => '+228 22 21 23 45',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ])->fresh()->toArray();

        $this->assertArrayNotHasKey(
            'email_normalized',
            $payload
        );

        $this->assertArrayNotHasKey(
            'phone_normalized',
            $payload
        );

        $this->assertArrayNotHasKey(
            'salon_id',
            $payload
        );
    }

    public function test_phone_verified_at_is_datetime(): void
    {
        $user = User::query()->create([
            'salon_id' => $this->salon()->id,
            'name' => 'Verified Phone',
            'email' => null,
            'phone' => '+228 22 21 23 46',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $user->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $user->refresh();

        $this->assertInstanceOf(
            \Illuminate\Support\Carbon::class,
            $user->phone_verified_at
        );
    }

    private function salon(): Salon
    {
        return Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();
    }

    private function secondSalon(): Salon
    {
        return Salon::query()->firstOrCreate(
            ['slug' => 'sab-esthetic'],
            [
                'name' => 'Sab Esthetic',
                'domain' => null,
                'is_active' => true,
                'is_default' => false,
                'settings' => [
                    'timezone' => 'Africa/Lome',
                ],
            ]
        );
    }
}
