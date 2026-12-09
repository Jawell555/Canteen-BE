<?php

namespace App\Models;

use App\Services\CanteenCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(fn () => CanteenCache::forgetAnnouncements());
        static::deleted(fn () => CanteenCache::forgetAnnouncements());
    }

    protected $fillable = [
        'title',
        'message',
        'type',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
