<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Article extends Model
{
    protected $table = 'articles';
    protected $guarded = [];
    protected function casts(): array { return ['published_at'=>'date:Y-m-d']; }
}
