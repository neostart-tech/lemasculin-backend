<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OpeningHour extends Model
{
    protected $table = 'opening_hours';
    protected $guarded = [];
    public $timestamps = false; protected $primaryKey = 'day_of_week'; public $incrementing = false; protected function casts(): array { return ['is_open'=>'boolean','ranges'=>'array']; }
}
