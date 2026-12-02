<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoapAttachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'soap_record_id',
        'uploaded_by',
        'original_name',
        'stored_path',
        'mime_type',
        'file_size',
        'attachment_type',
        'ocr_status',
        'ocr_raw_text',
        'ocr_extracted_json',
        'include_in_ppt',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'ocr_extracted_json' => 'array',
            'include_in_ppt' => 'boolean',
        ];
    }

    public function soapRecord(): BelongsTo
    {
        return $this->belongsTo(SoapRecord::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime_type, 'image/');
    }
}
