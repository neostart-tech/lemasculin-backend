<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Client extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id', 'user_id', 'first_name', 'last_name', 'email',
        'email_normalized', 'phone', 'phone_normalized', 'birthday',
        'gender', 'loyalty_points', 'client_category_id', 'preferences'
    ];

    protected $hidden = [
        'salon_id',
        'email_normalized',
        'phone_normalized',
    ];

    protected $casts = [
        'birthday' => 'date',
        'preferences' => 'array',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    public function category()
    {
        return $this->belongsTo(ClientCategory::class, 'client_category_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reservations()
    {
        return $this->hasMany(Reservation::class);
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function referrals()
    {
        return $this->hasMany(Referral::class, 'referrer_id');
    }

    public function referredBy()
    {
        return $this->hasOne(Referral::class, 'referree_id');
    }
}
