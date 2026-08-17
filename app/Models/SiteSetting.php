<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SiteSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'key',
        'value',
        'type',
        'group',
        'description',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected $casts = [
        'value' => 'string',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    /**
     * @return array<string, string>
     */
    public static function getGroup(
        string $group,
        int $salonId
    ): array {
        return self::query()
            ->where('salon_id', $salonId)
            ->where('group', $group)
            ->pluck('value', 'key')
            ->toArray();
    }
}
