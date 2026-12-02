<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoapRevision extends Model
{
    use HasFactory;

    protected $fillable = [
        'soap_record_id',
        'user_id',
        'version_number',
        'action',
        'original_snapshot',
        'ai_snapshot',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'original_snapshot' => 'array',
            'ai_snapshot' => 'array',
        ];
    }

    public function soapRecord(): BelongsTo
    {
        return $this->belongsTo(SoapRecord::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
