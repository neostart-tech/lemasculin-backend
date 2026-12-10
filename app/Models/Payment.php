<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $table = 'payments';
    protected $guarded = [];
    protected function casts(): array { return ['payload'=>'array']; } public function order() { return $this->belongsTo(Order::class); }
}
