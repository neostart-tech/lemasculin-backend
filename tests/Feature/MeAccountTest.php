<?php

namespace Tests\Feature;

use App\Models\Address;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeAccountTest extends TestCase
{
    use RefreshDatabase;

    private function addr(array $x = []): array
    {
        return array_merge(['label' => 'Maison', 'recipient' => 'Ama', 'phone' => '+228 90 11 22 33', 'city' => 'Lomé', 'district' => 'Adidogomé', 'details' => 'Près du carrefour', 'is_default' => false], $x);
    }

    public function test_adresses_une_seule_par_defaut_et_isolation(): void
    {
        $this->as('client');
        $a = $this->postJson('/api/me/addresses', $this->addr())->assertCreated()->assertJsonPath('is_default', true)->assertJsonPath('phone', '90112233')->json('id');
        $b = $this->postJson('/api/me/addresses', $this->addr(['label' => 'Bureau', 'is_default' => true]))->assertCreated()->json('id');
        $list = $this->getJson('/api/me/addresses')->assertOk()->json();
        $this->assertSame([$b, $a], array_column($list, 'id'));
        $this->assertCount(1, array_filter($list, fn ($x) => $x['is_default']));

        $this->putJson("/api/me/addresses/{$a}", $this->addr(['label' => 'Maison 2', 'is_default' => true]))->assertOk()->assertJsonPath('label', 'Maison 2');
        $this->assertSame(1, Address::where('is_default', true)->count());
        $this->deleteJson("/api/me/addresses/{$a}")->assertNoContent();
        $this->assertTrue((bool) Address::find($b)->is_default);

        $this->as('client');
        $this->putJson("/api/me/addresses/{$b}", $this->addr())->assertStatus(404);
        $this->deleteJson("/api/me/addresses/{$b}")->assertStatus(404);
        $this->assertNotNull(Address::find($b));
    }

    public function test_adresse_validation_et_limite(): void
    {
        $this->as('client');
        $this->postJson('/api/me/addresses', [])->assertStatus(422)->assertJsonValidationErrors(['recipient', 'phone', 'city', 'district', 'details']);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/me/addresses', $this->addr())->assertCreated();
        }
        $this->postJson('/api/me/addresses', $this->addr())->assertStatus(422);
    }

    public function test_adresses_refusees_aux_non_clients_et_anonymes(): void
    {
        $this->getJson('/api/me/addresses')->assertStatus(401);
        $this->as('admin');
        $this->getJson('/api/me/addresses')->assertStatus(403);
    }

    public function test_profil(): void
    {
        $this->makeUser('client', ['phone' => '91000000']);
        $this->as('client');
        $this->patchJson('/api/me', ['name' => ' Nouveau ', 'phone' => '+228 92 00 00 00'])->assertOk()->assertJsonPath('name', 'Nouveau')->assertJsonPath('phone', '92000000');
        $this->patchJson('/api/me', ['name' => 'N', 'phone' => '91 00 00 00'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->patchJson('/api/me', ['name' => '', 'phone' => 'abc'])->assertStatus(422)->assertJsonValidationErrors(['name', 'phone']);
        $this->patchJson('/api/me', ['name' => 'Nouveau', 'phone' => '92000000'])->assertOk();
    }

    public function test_mot_de_passe_et_revocation_des_autres_jetons(): void
    {
        $user = $this->makeUser('client', ['email' => 'c@test.tg']);
        $other = $user->createToken('autre');
        $login = $this->postJson('/api/auth/login', ['email' => 'c@test.tg', 'password' => 'password123'])->json('token');
        $this->assertSame(2, $user->tokens()->count());

        $h = ['Authorization' => 'Bearer '.$login];
        $this->putJson('/api/me/password', ['current_password' => 'faux', 'password' => 'nouveau-mdp1', 'password_confirmation' => 'nouveau-mdp1'], $h)
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->putJson('/api/me/password', ['current_password' => 'password123', 'password' => 'court', 'password_confirmation' => 'court'], $h)->assertStatus(422)->assertJsonValidationErrors('password');
        $this->putJson('/api/me/password', ['current_password' => 'password123', 'password' => 'nouveau-mdp1', 'password_confirmation' => 'nouveau-mdp1'], $h)->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        $this->assertNull(\Laravel\Sanctum\PersonalAccessToken::find($other->accessToken->id));
        $this->postJson('/api/auth/login', ['email' => 'c@test.tg', 'password' => 'nouveau-mdp1'])->assertOk();
    }
}
