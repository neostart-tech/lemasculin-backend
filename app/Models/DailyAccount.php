<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class DailyAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'date', 'opening_balance', 'closing_balance', 'total_income', 
        'total_expense', 'expected_cash', 'actual_cash', 
        'difference', 'status', 'notes', 'closed_by'
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected $casts = [
        'date' => 'date',
        'opening_balance' => 'decimal:2',
        'closing_balance' => 'decimal:2',
        'total_income' => 'decimal:2',
        'total_expense' => 'decimal:2',
        'expected_cash' => 'decimal:2',
        'actual_cash' => 'decimal:2',
        'difference' => 'decimal:2',
    ];

    public function closedBy()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
