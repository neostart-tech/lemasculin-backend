<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    protected $table = 'reservations';
    protected $guarded = [];
    protected function casts(): array { return ['service_ids'=>'array']; }
    public function staff() { return $this->belongsTo(User::class, 'staff_id'); }
    public function service() { return $this->belongsTo(Service::class); }
}
