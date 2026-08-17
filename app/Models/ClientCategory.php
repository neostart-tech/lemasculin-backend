<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ClientCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'name',
        'description',
        'color',
        'discount_percentage',
    ];

    protected $hidden = [
        'salon_id',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    public function clients()
    {
        return $this->hasMany(Client::class);
    }
}
