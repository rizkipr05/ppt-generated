<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Patient extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'medical_record_number',
        'full_name',
        'gender',
        'date_of_birth',
        'age',
        'phone',
        'address',
        'religion',
        'education_level',
        'occupation',
        'blood_type',
        'allergies_note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'age' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function soapRecords(): HasMany
    {
        return $this->hasMany(SoapRecord::class);
    }

    public function getComputedAgeAttribute(): ?int
    {
        if ($this->date_of_birth) {
            return $this->date_of_birth->age;
        }

        return $this->age;
    }

    public function getGenderLabelAttribute(): string
    {
        return match (strtoupper((string) $this->gender)) {
            'L', 'M', 'LAKI-LAKI' => 'Laki-laki',
            'P', 'F', 'PEREMPUAN' => 'Perempuan',
            default => (string) $this->gender,
        };
    }
}
