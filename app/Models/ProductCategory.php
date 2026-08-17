<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductCategory extends Model
{
    protected $fillable = [
        'salon_id',
        'name',
        'description',
    ];

    protected $hidden = [
        'salon_id',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }
}
