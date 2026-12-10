<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GalleryPhoto extends Model
{
    protected $table = 'gallery_photos';
    protected $guarded = [];
    protected function casts(): array { return ['styles'=>'array','is_visible'=>'boolean']; }
}
