<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
    protected $table = 'subscriptions';
    protected $guarded = [];
    protected function casts(): array { return ['services'=>'array','sold_on'=>'date:Y-m-d','starts_on'=>'date:Y-m-d','ends_on'=>'date:Y-m-d','cancelled_on'=>'date:Y-m-d']; } public function client() { return $this->belongsTo(Client::class); } public function visits() { return $this->hasMany(Visit::class); }
}
