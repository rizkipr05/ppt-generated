<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class SoapRecord extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_WAITING_REVIEW = 'waiting_review';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PPT_GENERATED = 'ppt_generated';

    public const STATUS_FAILED = 'failed';

    public const INPUT_MANUAL = 'manual';

    public const INPUT_OCR = 'ocr';

    protected $fillable = [
        'soap_code',
        'doctor_id',
        'patient_id',
        'created_by',
        'exam_date',
        'department',
        'preferred_ppt_template_id',
        'preferred_ppt_filename',
        'input_method',
        'status',
        'ai_generated_narrative',
        'ai_structured_json',
        'approved_narrative',
        'approved_at',
        'approved_by',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'exam_date' => 'date',
            'ai_structured_json' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    public static function statusOptions(): array
    {
        return [
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_PROCESSING => 'Processing',
            self::STATUS_WAITING_REVIEW => 'Waiting for Review',
            self::STATUS_APPROVED => 'Approved',
            self::STATUS_PPT_GENERATED => 'PPT Generated',
            self::STATUS_FAILED => 'Failed',
        ];
    }

    public function getStatusLabelAttribute(): string
    {
        return self::statusOptions()[$this->status] ?? ucfirst((string) $this->status);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function preferredTemplate(): BelongsTo
    {
        return $this->belongsTo(PptTemplate::class, 'preferred_ppt_template_id');
    }

    public function detail(): HasOne
    {
        return $this->hasOne(SoapDetail::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(SoapAttachment::class);
    }

    public function aiLogs(): HasMany
    {
        return $this->hasMany(AiProcessingLog::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(SoapRevision::class)->orderByDesc('version_number');
    }

    public function pptExports(): HasMany
    {
        return $this->hasMany(PptExport::class)->latest();
    }

    public function latestPptExport(): HasOne
    {
        return $this->hasOne(PptExport::class)->latestOfMany();
    }

    public function isEditableByDoctor(): bool
    {
        return in_array($this->status, [
            self::STATUS_DRAFT,
            self::STATUS_WAITING_REVIEW,
            self::STATUS_FAILED,
        ], true);
    }
}
