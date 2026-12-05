<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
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
        // Lead snapshot from natdemy-crm, shown in the same columns as "Registration Form Submitted Leads".
        'gender',
        'age',
        'place',
        'rating',
        'interest_status',
        'lead_status_title',
        'lead_source_title',
        'followup_date',
        'remarks',
        'last_reason',
        'last_reason_at',
        'lead_created_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'submitted_at' => 'datetime',
        'status_updated_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'age' => 'integer',
        'rating' => 'integer',
        'followup_date' => 'date',
        'last_reason_at' => 'datetime',
        'lead_created_at' => 'datetime',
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

    /**
     * Converted registrations leave this list and appear under "Converted leads", as they do on the reference page.
     */
    public function scopeNotConverted(Builder $query): Builder
    {
        return $query->whereDoesntHave('convertedLead');
    }

    /**
     * The filters of "Registration Form Submitted Leads": dates, lead status, source, course,
     * telecaller, rating, registration status and search.
     *
     * @param  array{date_from?: string, date_to?: string, lead_status?: string, lead_source?: string, course_id?: int, telecaller?: string, rating?: string, registration_status?: string, search_key?: string}  $filters
     */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        $statusMap = [
            'pending' => self::STATUS_PENDING,
            'approved' => self::STATUS_APPROVED,
            'rejected' => self::STATUS_REJECTED,
        ];

        $status = $filters['registration_status'] ?? 'pending';
        if (isset($statusMap[$status])) {
            $query->where('status', $statusMap[$status]);
        }

        if (! empty($filters['date_from']) && ! empty($filters['date_to'])) {
            $query->whereBetween('lead_created_at', [$filters['date_from'].' 00:00:00', $filters['date_to'].' 23:59:59']);
        }

        if (! empty($filters['lead_status'])) {
            $query->where('lead_status_title', $filters['lead_status']);
        }

        if (! empty($filters['lead_source'])) {
            $query->where('lead_source_title', $filters['lead_source']);
        }

        if (! empty($filters['course_id'])) {
            $query->where('course_id', (int) $filters['course_id']);
        }

        if (! empty($filters['telecaller'])) {
            $query->where('sales_user_name', $filters['telecaller']);
        }

        if (! empty($filters['rating'])) {
            $query->where('rating', (int) $filters['rating']);
        }

        if (! empty($filters['search_key'])) {
            $search = $filters['search_key'];
            $query->where(function (Builder $builder) use ($search) {
                $builder->where('student_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('lead_code', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    /**
     * Label and bootstrap colour for the interest status, as the reference page shows them.
     *
     * @return array{label: string, color: string}|null
     */
    public function interestBadge(): ?array
    {
        return match ($this->interest_status) {
            'hot' => ['label' => 'Hot', 'color' => 'danger'],
            'warm' => ['label' => 'Warm', 'color' => 'warning'],
            'cold' => ['label' => 'Cold', 'color' => 'info'],
            default => null,
        };
    }
}
