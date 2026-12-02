<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Doctor extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'nip',
        'str_number',
        'sip_number',
        'specialization',
        'department',
        'title_prefix',
        'title_suffix',
        'phone',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function soapRecords(): HasMany
    {
        return $this->hasMany(SoapRecord::class);
    }

    public function getFullNameWithTitleAttribute(): string
    {
        $parts = array_filter([
            $this->title_prefix,
            $this->user?->name,
        ]);

        $name = implode(' ', $parts);
        if ($this->title_suffix) {
            $name .= ', ' . $this->title_suffix;
        }

        return $name ?: 'Dokter';
    }
}
