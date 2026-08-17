<?php

namespace App\Models;

use App\Support\PhoneNormalizer;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'salon_id',
        'name',
        'email',
        'phone',
        'password',
        'role',
        'active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'salon_id',
        'email_normalized',
        'phone_normalized',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            $email = is_string($user->email)
                ? mb_strtolower(trim($user->email))
                : null;

            $email = $email === ''
                ? null
                : $email;

            $phone = is_string($user->phone)
                ? trim($user->phone)
                : null;

            $phone = $phone === ''
                ? null
                : $phone;

            $phoneNormalized = $phone !== null
                ? PhoneNormalizer::normalize($phone)
                : null;

            if ($phone !== null && $phoneNormalized === '') {
                throw ValidationException::withMessages([
                    'phone' => [
                        'Le numéro de téléphone est invalide.',
                    ],
                ]);
            }

            if ($email === null && $phoneNormalized === null) {
                throw ValidationException::withMessages([
                    'identity' => [
                        'Une adresse email ou un numéro de téléphone est requis.',
                    ],
                ]);
            }

            $user->email = $email;
            $user->email_normalized = $email;
            $user->phone = $phone;
            $user->phone_normalized = $phoneNormalized;
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
        ];
    }

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    public function employee()
    {
        return $this->hasOne(Employee::class);
    }

    public function createdEmployeeUnavailabilities()
    {
        return $this->hasMany(
            EmployeeUnavailability::class,
            'created_by'
        );
    }

    public function reservationReschedules()
    {
        return $this->hasMany(
            ReservationReschedule::class,
            'rescheduled_by_user_id'
        );
    }
}
