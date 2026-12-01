<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SalesCrmRegistration extends Model
{
    public const STATUS_PENDING = 'Pending';
    public const STATUS_APPROVED = 'Approved';
    public const STATUS_REJECTED = 'Rejected';

    protected $fillable = [
        'natdemy_lead_id',
        'lead_code',
        'student_name',
        'phone',
        'whatsapp',
        'email',
        'course_id',
        'batch_id',
        'course_title',
        'batch_title',
        'payload',
        'passport_photo_url',
        'document_proof_url',
        'status',
        'sales_user_name',
        'submitted_at',
        'status_updated_at',
        'review_remark',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'submitted_at' => 'datetime',
        'status_updated_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function convertedLead(): HasOne
    {
        return $this->hasOne(SalesCrmConvertedLead::class, 'sales_crm_registration_id');
    }
}
