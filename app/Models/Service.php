<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Service extends Model
{
    protected $table = 'services';
    protected $guarded = [];
    protected function casts(): array { return ['featured'=>'boolean','is_active'=>'boolean']; }
}
