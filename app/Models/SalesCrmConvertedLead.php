<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesCrmConvertedLead extends Model
{
    protected $fillable = [
        'natdemy_lead_id',
        'sales_crm_registration_id',
        'name',
        'code',
        'phone',
        'email',
        'dob',
        'course_id',
        'batch_id',
        'total_amount',
        'remarks',
        'payload',
        'converted_at',
    ];

    protected $casts = [
        'dob' => 'date',
        'total_amount' => 'decimal:2',
        'payload' => 'array',
        'converted_at' => 'datetime',
    ];

    public function registration(): BelongsTo
    {
        return $this->belongsTo(SalesCrmRegistration::class, 'sales_crm_registration_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalesCrmPayment::class, 'sales_crm_converted_lead_id');
    }
}
