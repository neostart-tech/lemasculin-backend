<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    protected $table = 'clients';
    protected $guarded = [];

    public function staff() { return $this->belongsTo(User::class, 'staff_id'); }
    public function referrer() { return $this->belongsTo(Client::class, 'referrer_id'); }
    public function visits() { return $this->hasMany(Visit::class); }
    public function subscriptions() { return $this->hasMany(Subscription::class); }
}
