<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ClientCategory extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'description', 'color', 'discount_percentage'];

    public function clients()
    {
        return $this->hasMany(Client::class);
    }
}
