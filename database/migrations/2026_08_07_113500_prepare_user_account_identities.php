<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertBackfillIsSafe();

        Schema::table('users', function (Blueprint $table): void {
            if (!Schema::hasColumn('users', 'email_normalized')) {
                $table->string('email_normalized', 191)->nullable()->after('email');
            }

            if (!Schema::hasColumn('users', 'phone')) {
                $table->string('phone', 50)->nullable()->after('email_verified_at');
            }

            if (!Schema::hasColumn('users', 'phone_normalized')) {
                $table->string('phone_normalized', 50)->nullable()->after('phone');
            }

            if (!Schema::hasColumn('users', 'phone_verified_at')) {
                $table->timestamp('phone_verified_at')->nullable()->after('phone_normalized');
            }
        });

        $this->backfillEmails();
        $this->backfillPhones();

        if (!$this->indexExists('users', 'users_salon_email_normalized_unique')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unique(
                    ['salon_id', 'email_normalized'],
                    'users_salon_email_normalized_unique'
                );
            });
        }

        if (!$this->indexExists('users', 'users_salon_phone_normalized_unique')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unique(
                    ['salon_id', 'phone_normalized'],
                    'users_salon_phone_normalized_unique'
                );
            });
        }

        $this->dropUniqueIfExists('users', 'users_email_unique');

        Schema::table('users', function (Blueprint $table): void {
            $table->string('email', 191)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (
            DB::table('users')
                ->where(function ($query): void {
                    $query->whereNull('email')->orWhere('email', '');
                })
                ->exists()
        ) {
            throw new RuntimeException(
                'Cannot rollback while phone-only users exist.'
            );
        }

        $this->assertGlobalEmailUniquenessCanBeRestored();

        $this->dropUniqueIfExists('users', 'users_salon_email_normalized_unique');
        $this->dropUniqueIfExists('users', 'users_salon_phone_normalized_unique');

        Schema::table('users', function (Blueprint $table): void {
            $table->string('email', 191)->nullable(false)->change();
        });

        if (!$this->indexExists('users', 'users_email_unique')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unique('email', 'users_email_unique');
            });
        }

        Schema::table('users', function (Blueprint $table): void {
            foreach (
                [
                    'email_normalized',
                    'phone',
                    'phone_normalized',
                    'phone_verified_at',
                ] as $column
            ) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function backfillEmails(): void
    {
        foreach (
            DB::table('users')->select(['id', 'email'])->orderBy('id')->get()
            as $user
        ) {
            DB::table('users')
                ->where('id', $user->id)
                ->update([
                    'email_normalized' => $this->normalizeEmail($user->email),
                ]);
        }
    }

    private function backfillPhones(): void
    {
        $byUser = [];

        foreach (
            DB::table('clients')
                ->whereNotNull('user_id')
                ->select(['id', 'user_id', 'phone'])
                ->orderBy('id')
                ->get()
            as $client
        ) {
            $normalized = $this->normalizePhone((string) $client->phone);

            if ($normalized === null) {
                continue;
            }

            $byUser[(int) $client->user_id][$normalized] = [
                'phone' => trim((string) $client->phone),
                'normalized' => $normalized,
            ];
        }

        foreach ($byUser as $userId => $phones) {
            if (count($phones) !== 1) {
                throw new RuntimeException(
                    "Ambiguous phone backfill for user [{$userId}]."
                );
            }

            $candidate = array_values($phones)[0];

            DB::table('users')
                ->where('id', $userId)
                ->update([
                    'phone' => $candidate['phone'],
                    'phone_normalized' => $candidate['normalized'],
                ]);
        }
    }

    private function assertBackfillIsSafe(): void
    {
        if (
            DB::table('clients as c')
                ->join('users as u', 'u.id', '=', 'c.user_id')
                ->whereColumn('c.salon_id', '!=', 'u.salon_id')
                ->exists()
        ) {
            throw new RuntimeException(
                'Cross-salon Client -> User links prevent backfill.'
            );
        }

        $emailGroups = [];

        foreach (
            DB::table('users')->select(['id', 'salon_id', 'email'])->get()
            as $user
        ) {
            $normalized = $this->normalizeEmail($user->email);

            if ($normalized === null) {
                continue;
            }

            $emailGroups[(int) $user->salon_id.'|'.$normalized][] = (int) $user->id;
        }

        foreach ($emailGroups as $ids) {
            if (count($ids) > 1) {
                throw new RuntimeException(
                    'Normalized email collision inside one salon.'
                );
            }
        }

        $phonesByUser = [];
        $usersBySalonPhone = [];

        foreach (
            DB::table('clients')
                ->whereNotNull('user_id')
                ->select(['salon_id', 'user_id', 'phone'])
                ->get()
            as $client
        ) {
            $normalized = $this->normalizePhone((string) $client->phone);

            if ($normalized === null) {
                continue;
            }

            $userId = (int) $client->user_id;
            $salonId = (int) $client->salon_id;

            $phonesByUser[$userId][$normalized] = true;
            $usersBySalonPhone[$salonId.'|'.$normalized][$userId] = true;
        }

        foreach ($phonesByUser as $phones) {
            if (count($phones) > 1) {
                throw new RuntimeException(
                    'One user has multiple normalized phone candidates.'
                );
            }
        }

        foreach ($usersBySalonPhone as $users) {
            if (count($users) > 1) {
                throw new RuntimeException(
                    'One normalized phone maps to multiple users in a salon.'
                );
            }
        }
    }

    private function assertGlobalEmailUniquenessCanBeRestored(): void
    {
        if (
            DB::table('users')
                ->selectRaw(
                    'LOWER(TRIM(email)) AS normalized_email, COUNT(*) AS aggregate'
                )
                ->whereNotNull('email')
                ->where('email', '!=', '')
                ->groupByRaw('LOWER(TRIM(email))')
                ->havingRaw('COUNT(*) > 1')
                ->exists()
        ) {
            throw new RuntimeException(
                'Cannot restore global users.email uniqueness.'
            );
        }
    }

    private function normalizeEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $normalized = mb_strtolower(trim($email));

        return $normalized === '' ? null : $normalized;
    }

    private function normalizePhone(string $phone): ?string
    {
        $trimmed = trim($phone);

        if ($trimmed === '') {
            return null;
        }

        $international = str_starts_with($trimmed, '+');
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $international = true;
        }

        if ($digits === '') {
            return null;
        }

        return $international ? '+'.$digits : $digits;
    }

    private function indexExists(string $table, string $indexName): bool
    {
        return collect(Schema::getIndexes($table))
            ->contains(
                static fn (array $index): bool =>
                    ($index['name'] ?? null) === $indexName
            );
    }

    private function dropUniqueIfExists(
        string $table,
        string $indexName
    ): void {
        if (!$this->indexExists($table, $indexName)) {
            return;
        }

        Schema::table(
            $table,
            static function (Blueprint $table) use ($indexName): void {
                $table->dropUnique($indexName);
            }
        );
    }
};
