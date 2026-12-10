<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Package extends Model
{
    protected $table = 'packages';
    protected $guarded = [];
    protected function casts(): array { return ['is_active'=>'boolean','show_on_site'=>'boolean']; } public function services() { return $this->belongsToMany(Service::class); }
}
