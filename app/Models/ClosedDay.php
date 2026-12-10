<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClosedDay extends Model
{
    protected $table = 'closed_days';
    protected $guarded = [];
    protected function casts(): array { return ['date'=>'date:Y-m-d']; }
}
