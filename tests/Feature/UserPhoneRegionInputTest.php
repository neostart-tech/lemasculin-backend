<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Tests\TestCase;

class UserPhoneRegionInputTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;

    private Salon $sabEsthetic;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leMasculin = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->sabEsthetic = Salon::query()->create([
            'name' => 'Sab Esthetic',
            'slug' => 'sab-esthetic',
            'domain' => null,
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);
    }

    public function test_admin_can_create_phone_only_user_from_national_number(): void
    {
        $admin = $this->admin($this->leMasculin);

        Sanctum::actingAs($admin);

        [$national, $e164] = $this->example('FR');

        $response = $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'French Phone User',
                'phone' => $national,
                'phone_country' => 'FR',
                'role' => 'staff',
                'password' => 'phone-only-password',
                'password_confirmation' => (
                    'phone-only-password'
                ),
            ]
        )
            ->assertCreated()
            ->assertJsonPath('phone', $e164)
            ->assertJsonMissingPath('phone_country')
            ->assertJsonMissingPath('phone_normalized');

        $userId = (int) $response->json('id');

        $user = User::query()->findOrFail($userId);

        $this->assertNull($user->email);

        $this->assertSame(
            $e164,
            $user->getRawOriginal('phone_normalized')
        );

        $this->assertNull($user->phone_verified_at);
    }

    public function test_admin_can_create_email_and_international_phone_without_region(): void
    {
        $admin = $this->admin($this->leMasculin);

        Sanctum::actingAs($admin);

        [, $e164, $international] =
            $this->example('GB');

        $email = Str::uuid().'@example.test';

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'International User',
                'email' => $email,
                'phone' => $international,
                'role' => 'staff',
                'password' => 'international-password',
                'password_confirmation' => (
                    'international-password'
                ),
            ]
        )
            ->assertCreated()
            ->assertJsonPath('email', $email)
            ->assertJsonPath('phone', $e164);
    }

    public function test_national_phone_without_country_is_rejected(): void
    {
        $admin = $this->admin($this->leMasculin);

        Sanctum::actingAs($admin);

        [$national] = $this->example('FR');

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Missing Region',
                'phone' => $national,
                'role' => 'staff',
                'password' => 'missing-region-password',
                'password_confirmation' => (
                    'missing-region-password'
                ),
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_unknown_phone_country_is_rejected(): void
    {
        $admin = $this->admin($this->leMasculin);

        Sanctum::actingAs($admin);

        [$national] = $this->example('FR');

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Unknown Region',
                'phone' => $national,
                'phone_country' => 'XX',
                'role' => 'staff',
                'password' => 'unknown-region-password',
                'password_confirmation' => (
                    'unknown-region-password'
                ),
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'phone_country',
            ]);
    }

    public function test_phone_country_without_phone_is_rejected(): void
    {
        $admin = $this->admin($this->leMasculin);

        Sanctum::actingAs($admin);

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Country Without Phone',
                'email' => Str::uuid().'@example.test',
                'phone_country' => 'FR',
                'role' => 'staff',
                'password' => 'country-only-password',
                'password_confirmation' => (
                    'country-only-password'
                ),
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'phone_country',
            ]);
    }

    public function test_creation_requires_at_least_one_identity(): void
    {
        $admin = $this->admin($this->leMasculin);

        Sanctum::actingAs($admin);

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'No Identity',
                'role' => 'staff',
                'password' => 'no-identity-password',
                'password_confirmation' => (
                    'no-identity-password'
                ),
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['identity']);
    }

    public function test_same_canonical_phone_is_rejected_in_same_salon(): void
    {
        $admin = $this->admin($this->leMasculin);

        Sanctum::actingAs($admin);

        [$national, $e164] = $this->example('FR');

        $this->phoneUser(
            $this->leMasculin,
            $e164
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Duplicate Phone',
                'phone' => $national,
                'phone_country' => 'FR',
                'role' => 'staff',
                'password' => 'duplicate-phone-password',
                'password_confirmation' => (
                    'duplicate-phone-password'
                ),
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_same_canonical_phone_is_allowed_in_other_salon(): void
    {
        $admin = $this->admin($this->leMasculin);

        Sanctum::actingAs($admin);

        [$national, $e164] = $this->example('FR');

        $this->phoneUser(
            $this->sabEsthetic,
            $e164
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Local Phone',
                'phone' => $national,
                'phone_country' => 'FR',
                'role' => 'staff',
                'password' => 'local-phone-password',
                'password_confirmation' => (
                    'local-phone-password'
                ),
            ]
        )->assertCreated();
    }

    public function test_admin_cannot_add_login_phone_without_verification_flow(): void
    {
        $admin = $this->admin($this->leMasculin);

        $target = $this->emailUser(
            $this->leMasculin,
            'staff'
        );

        Sanctum::actingAs($admin);

        [$national] = $this->example('SN');

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'phone' => $national,
                'phone_country' => 'SN',
                'role' => 'staff',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'phone',
            ]);

        $fresh = $target->fresh();

        $this->assertNull($fresh->phone);
        $this->assertNull(
            $fresh->phone_normalized
        );
    }

    public function test_admin_cannot_replace_verified_phone_without_verification_flow(): void
    {
        $admin = $this->admin($this->leMasculin);

        [, $oldE164] = $this->example('TG');
        [$newNational] = $this->example('FR');

        $target = $this->phoneUser(
            $this->leMasculin,
            $oldE164,
            verified: true
        );

        $token = $target
            ->createToken('verified-phone-session');

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => null,
                'phone' => $newNational,
                'phone_country' => 'FR',
                'role' => 'staff',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'phone',
            ]);

        $fresh = $target->fresh();

        $this->assertSame(
            $oldE164,
            $fresh->phone_normalized
        );
        $this->assertNotNull(
            $fresh->phone_verified_at
        );

        $this->assertDatabaseHas(
            'personal_access_tokens',
            ['id' => $token->accessToken->id]
        );
    }

    public function test_reformatting_same_phone_preserves_verification_and_sessions(): void
    {
        $admin = $this->admin($this->leMasculin);

        [, $e164, $international] =
            $this->example('FR');

        $target = $this->phoneUser(
            $this->leMasculin,
            $e164,
            verified: true
        );

        $token = $target
            ->createToken('same-phone-session');

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => null,
                'phone' => $international,
                'role' => 'staff',
            ]
        )->assertOk();

        $fresh = $target->fresh();

        $this->assertNotNull(
            $fresh->phone_verified_at
        );

        $this->assertDatabaseHas(
            'personal_access_tokens',
            ['id' => $token->accessToken->id]
        );
    }

    public function test_update_cannot_remove_last_identity(): void
    {
        $admin = $this->admin($this->leMasculin);

        [, $e164] = $this->example('TG');

        $target = $this->phoneUser(
            $this->leMasculin,
            $e164
        );

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => null,
                'phone' => null,
                'role' => 'staff',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['identity']);

        $this->assertSame(
            $e164,
            $target->fresh()
                ->getRawOriginal('phone_normalized')
        );
    }

    private function admin(
        Salon $salon
    ): User {
        return $this->emailUser(
            $salon,
            'admin'
        );
    }

    private function emailUser(
        Salon $salon,
        string $role
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => $role,
            'active' => true,
        ]);
    }

    private function phoneUser(
        Salon $salon,
        string $phone,
        bool $verified = false
    ): User {
        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Phone '.Str::random(8),
            'email' => null,
            'phone' => $phone,
            'password' => Hash::make('test-password'),
            'role' => 'staff',
            'active' => true,
        ]);

        if ($verified) {
            $user->forceFill([
                'phone_verified_at' => now(),
            ])->save();
        }

        return $user->fresh();
    }

    private function postForSalon(
        Salon $salon,
        string $uri,
        array $data
    ) {
        return $this
            ->withHeader(
                'X-Salon-Slug',
                $salon->slug
            )
            ->postJson($uri, $data);
    }

    private function putForSalon(
        Salon $salon,
        string $uri,
        array $data
    ) {
        return $this
            ->withHeader(
                'X-Salon-Slug',
                $salon->slug
            )
            ->putJson($uri, $data);
    }

    private function example(
        string $region
    ): array {
        $util = PhoneNumberUtil::getInstance();

        $example = $util->getExampleNumber($region);

        $this->assertNotNull(
            $example,
            "No example available for {$region}."
        );

        $this->assertTrue(
            $util->isValidNumberForRegion(
                $example,
                $region
            )
        );

        return [
            $util->format(
                $example,
                PhoneNumberFormat::NATIONAL
            ),
            $util->format(
                $example,
                PhoneNumberFormat::E164
            ),
            $util->format(
                $example,
                PhoneNumberFormat::INTERNATIONAL
            ),
        ];
    }
}
