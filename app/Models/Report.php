<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Report extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'type',
        'title',
        'content',
        'start_date',
        'end_date',
        'generated_by',
        'file_path',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected $casts = [
        'content' => 'array',
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function generatedBy()
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }
}
