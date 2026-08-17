<?php

use App\Support\PhoneNormalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const EMAIL_INDEX =
        'clients_salon_email_normalized_unique';

    private const PHONE_INDEX =
        'clients_salon_phone_normalized_unique';

    public function up(): void
    {
        if (
            Schema::hasColumn(
                'clients',
                'email_normalized'
            )
            || Schema::hasColumn(
                'clients',
                'phone_normalized'
            )
        ) {
            throw new RuntimeException(
                'Client normalized identity columns already exist.'
            );
        }

        Schema::table(
            'clients',
            function (Blueprint $table): void {
                $table->string(
                    'email_normalized',
                    191
                )
                    ->nullable()
                    ->after('email');

                $table->string(
                    'phone_normalized',
                    50
                )
                    ->nullable()
                    ->after('phone');
            }
        );

        $this->backfill();

        $this->assertNoNormalizedCollisions();

        Schema::table(
            'clients',
            function (Blueprint $table): void {
                /*
                 * phone_normalized stays nullable during the transition.
                 * Historical and non-authentication client records can still
                 * contain legacy or synthetic phone values. Only canonical
                 * values may participate in identity linking.
                 */
                $table->unique(
                    [
                        'salon_id',
                        'email_normalized',
                    ],
                    self::EMAIL_INDEX
                );

                $table->unique(
                    [
                        'salon_id',
                        'phone_normalized',
                    ],
                    self::PHONE_INDEX
                );
            }
        );
    }

    public function down(): void
    {
        if (
            !Schema::hasColumn(
                'clients',
                'email_normalized'
            )
            && !Schema::hasColumn(
                'clients',
                'phone_normalized'
            )
        ) {
            return;
        }

        Schema::table(
            'clients',
            function (Blueprint $table): void {
                if (
                    Schema::hasColumn(
                        'clients',
                        'email_normalized'
                    )
                ) {
                    $table->dropUnique(
                        self::EMAIL_INDEX
                    );
                }

                if (
                    Schema::hasColumn(
                        'clients',
                        'phone_normalized'
                    )
                ) {
                    $table->dropUnique(
                        self::PHONE_INDEX
                    );
                }
            }
        );

        Schema::table(
            'clients',
            function (Blueprint $table): void {
                $columns = [];

                if (
                    Schema::hasColumn(
                        'clients',
                        'email_normalized'
                    )
                ) {
                    $columns[] = 'email_normalized';
                }

                if (
                    Schema::hasColumn(
                        'clients',
                        'phone_normalized'
                    )
                ) {
                    $columns[] = 'phone_normalized';
                }

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            }
        );
    }

    private function backfill(): void
    {
        foreach (
            DB::table('clients')
                ->select([
                    'id',
                    'salon_id',
                    'email',
                    'phone',
                ])
                ->orderBy('id')
                ->get()
            as $client
        ) {
            $email = $this->normalizeEmail(
                $client->email
            );

            $phone = $this->normalizePhone(
                (string) $client->phone,
                (int) $client->id
            );

            DB::table('clients')
                ->where('id', $client->id)
                ->where(
                    'salon_id',
                    $client->salon_id
                )
                ->update([
                    'email_normalized' => $email,
                    'phone_normalized' => $phone,
                ]);
        }
    }

    private function normalizeEmail(
        mixed $email
    ): ?string {
        if ($email === null) {
            return null;
        }

        if (!is_string($email)) {
            throw new RuntimeException(
                'Client email must be a string or null.'
            );
        }

        $normalized = mb_strtolower(
            trim($email)
        );

        return $normalized === ''
            ? null
            : $normalized;
    }

    private function normalizePhone(
        string $phone,
        int $clientId
    ): string {
        $trimmed = trim($phone);

        if ($trimmed === '') {
            throw new RuntimeException(
                "Client [{$clientId}] has an empty phone."
            );
        }

        if (
            !str_starts_with(
                $trimmed,
                '+'
            )
            && !str_starts_with(
                $trimmed,
                '00'
            )
        ) {
            throw new RuntimeException(
                "Client [{$clientId}] phone is not international."
            );
        }

        try {
            $normalized = PhoneNormalizer::normalize(
                $trimmed,
                null
            );
        } catch (Throwable $exception) {
            throw new RuntimeException(
                "Client [{$clientId}] phone cannot be normalized.",
                previous: $exception
            );
        }

        if ($normalized === '') {
            throw new RuntimeException(
                "Client [{$clientId}] phone normalized to empty."
            );
        }

        return $normalized;
    }

    private function assertNoNormalizedCollisions(): void
    {
        $phoneCollision = DB::table('clients')
            ->selectRaw(
                'salon_id, phone_normalized, COUNT(*) AS aggregate'
            )
            ->groupBy(
                'salon_id',
                'phone_normalized'
            )
            ->havingRaw(
                'COUNT(*) > 1'
            )
            ->exists();

        if ($phoneCollision) {
            throw new RuntimeException(
                'Normalized client phone collision inside one salon.'
            );
        }

        $emailCollision = DB::table('clients')
            ->selectRaw(
                'salon_id, email_normalized, COUNT(*) AS aggregate'
            )
            ->whereNotNull(
                'email_normalized'
            )
            ->groupBy(
                'salon_id',
                'email_normalized'
            )
            ->havingRaw(
                'COUNT(*) > 1'
            )
            ->exists();

        if ($emailCollision) {
            throw new RuntimeException(
                'Normalized client email collision inside one salon.'
            );
        }
    }
};
