<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Gateway extends Model
{
    /** @use HasFactory<\Database\Factories\GatewayFactory> */
    use HasFactory;

    protected $fillable = [
        'semoa_id',
        'reference',
        'libelle',
        'methode',
        'psp',
        'logo_url',
        'actif',
    ];
}
