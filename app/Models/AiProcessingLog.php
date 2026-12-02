<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiProcessingLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'soap_record_id',
        'user_id',
        'process_type',
        'provider',
        'model',
        'endpoint',
        'status',
        'request_payload',
        'response_payload',
        'error_message',
        'prompt_tokens',
        'completion_tokens',
        'duration_ms',
    ];

    protected function casts(): array
    {
        return [
            'request_payload' => 'array',
            'response_payload' => 'array',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'duration_ms' => 'integer',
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
