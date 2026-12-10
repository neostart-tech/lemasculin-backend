<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Visit extends Model
{
    protected $table = 'visits';
    protected $guarded = [];
    protected function casts(): array { return ['visited_on'=>'date:Y-m-d']; } public function client() { return $this->belongsTo(Client::class); }
}
