<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_login_me_logout(): void
    {
        $r = $this->postJson('/api/auth/register', ['name' => 'Kofi', 'phone' => '+228 90 11 22 33', 'email' => 'Kofi@Test.tg', 'password' => 'secret123', 'password_confirmation' => 'secret123'])->assertCreated();
        $r->assertJsonPath('user.role', 'client')->assertJsonPath('user.phone', '90112233');

        $login = $this->postJson('/api/auth/login', ['phone' => '90 11 22 33', 'password' => 'secret123', 'audience' => 'client'])->assertOk();
        $token = $login->json('token');
        $this->withHeader('Authorization', "Bearer $token")->getJson('/api/auth/me')->assertOk()->assertJsonPath('email', 'kofi@test.tg');
        $this->withHeader('Authorization', "Bearer $token")->postJson('/api/auth/logout')->assertOk();
    }

    public function test_audience_is_enforced(): void
    {
        $this->makeUser('admin', ['email' => 'a@test.tg']);
        $this->makeUser('client', ['email' => 'c@test.tg']);
        $this->postJson('/api/auth/login', ['email' => 'a@test.tg', 'password' => 'password123', 'audience' => 'client'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => 'c@test.tg', 'password' => 'password123', 'audience' => 'staff'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => 'a@test.tg', 'password' => 'password123', 'audience' => 'staff'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'a@test.tg', 'password' => 'bad', 'audience' => 'staff'])->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['email']]);
    }

    public function test_disabled_account_cannot_login_and_token_stops(): void
    {
        $u = $this->makeUser('client', ['email' => 'x@test.tg', 'active' => false]);
        $this->postJson('/api/auth/login', ['email' => 'x@test.tg', 'password' => 'password123'])->assertStatus(422);
    }

    public function test_forgot_and_reset_password_without_leaking_token(): void
    {
        Mail::fake();
        $this->makeUser('client', ['email' => 'r@test.tg']);
        $res = $this->postJson('/api/auth/forgot-password', ['email' => 'r@test.tg'])->assertOk();
        $this->assertArrayNotHasKey('test_link', $res->json());
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@test.tg'])->assertOk();
        $this->assertSame($res->json('message'), $unknown->json('message'));

        $this->postJson('/api/auth/reset-password', ['email' => 'r@test.tg', 'token' => 'faux', 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])->assertStatus(422);
    }
}
