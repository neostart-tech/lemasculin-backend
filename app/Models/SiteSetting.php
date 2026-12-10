<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SiteSetting extends Model
{
    protected $table = 'site_settings';
    protected $guarded = [];
    public $incrementing = false; protected $primaryKey = 'key'; protected $keyType = 'string'; protected function casts(): array { return ['value'=>'array']; }
}
