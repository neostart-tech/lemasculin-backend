<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationSchemaIntegrityTest extends TestCase
{
    use DatabaseMigrations;

    public function test_authentication_schema_matches_security_contract(): void
    {
        $this->assertTrue(
            Schema::hasColumn('users', 'active')
        );

        $this->assertTrue(
            Schema::hasColumn(
                'password_reset_tokens',
                'id'
            )
        );

        $this->assertTrue(
            Schema::hasColumn(
                'password_reset_tokens',
                'salon_id'
            )
        );

        $engine = DB::table('information_schema.tables')
            ->where(
                'table_schema',
                DB::connection()->getDatabaseName()
            )
            ->where(
                'table_name',
                'password_reset_tokens'
            )
            ->value('engine');

        $this->assertSame(
            'InnoDB',
            $engine
        );

        $indexes = Schema::getIndexes(
            'password_reset_tokens'
        );

        $this->assertTrue(
            collect($indexes)->contains(
                static fn (array $index): bool =>
                    $index['name']
                        === 'password_reset_tokens_salon_email_unique'
                    && $index['unique'] === true
                    && $index['columns'] === [
                        'salon_id',
                        'email',
                    ]
            )
        );
    }

    public function test_same_reset_email_is_allowed_in_different_salons(): void
    {
        $first = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $second = $this->salon('Second', 'second-reset');

        $email = Str::uuid().'@example.test';

        foreach ([$first, $second] as $salon) {
            DB::table('password_reset_tokens')->insert([
                'salon_id' => $salon->id,
                'email' => $email,
                'token' => Hash::make(Str::random(32)),
                'created_at' => now(),
            ]);
        }

        $this->assertSame(
            2,
            DB::table('password_reset_tokens')
                ->where('email', $email)
                ->count()
        );
    }

    public function test_duplicate_reset_email_in_same_salon_is_rejected(): void
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $email = Str::uuid().'@example.test';

        DB::table('password_reset_tokens')->insert([
            'salon_id' => $salon->id,
            'email' => $email,
            'token' => Hash::make('first-token'),
            'created_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('password_reset_tokens')->insert([
            'salon_id' => $salon->id,
            'email' => $email,
            'token' => Hash::make('second-token'),
            'created_at' => now(),
        ]);
    }

    public function test_deleting_salon_cascades_reset_tokens(): void
    {
        $salon = $this->salon(
            'Cascade Salon',
            'cascade-reset'
        );

        DB::table('password_reset_tokens')->insert([
            'salon_id' => $salon->id,
            'email' => Str::uuid().'@example.test',
            'token' => Hash::make('cascade-token'),
            'created_at' => now(),
        ]);

        $this->assertDatabaseHas(
            'password_reset_tokens',
            ['salon_id' => $salon->id]
        );

        $salon->delete();

        $this->assertDatabaseMissing(
            'password_reset_tokens',
            ['salon_id' => $salon->id]
        );
    }

    public function test_authentication_migration_up_is_idempotent(): void
    {
        $migration = require database_path(
            'migrations/'
            .'2026_08_06_131500_'
            .'harden_authentication_foundation.php'
        );

        $migration->up();
        $migration->up();

        $this->assertTrue(
            Schema::hasColumn('users', 'active')
        );

        $this->assertTrue(
            Schema::hasColumn(
                'password_reset_tokens',
                'salon_id'
            )
        );

        $this->assertTrue(
            Schema::hasColumn(
                'password_reset_tokens',
                'id'
            )
        );
    }

    public function test_new_users_are_active_by_default(): void
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Default Active',
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('default-active-password'),
            'role' => 'staff',
        ]);

        $this->assertTrue(
            $user->fresh()->active
        );
    }

    private function salon(
        string $name,
        string $slug
    ): Salon {
        return Salon::query()->create([
            'name' => $name,
            'slug' => $slug,
            'domain' => null,
            'is_active' => true,
            'is_default' => false,
            'settings' => [],
        ]);
    }
}
