<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PptExport extends Model
{
    use HasFactory;

    protected $fillable = [
        'soap_record_id',
        'ppt_template_id',
        'generated_by',
        'file_name',
        'file_path',
        'file_size',
        'slide_count',
        'status',
        'error_message',
        'download_count',
        'last_downloaded_at',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'slide_count' => 'integer',
            'download_count' => 'integer',
            'last_downloaded_at' => 'datetime',
        ];
    }

    public function soapRecord(): BelongsTo
    {
        return $this->belongsTo(SoapRecord::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(PptTemplate::class, 'ppt_template_id');
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
