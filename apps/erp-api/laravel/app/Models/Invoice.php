<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Invoice extends Model
{
    protected $fillable = [
        'invoice_number',
        'vendor_id',
        'purchase_order_id',
        'file_path',
        'status',
        'extracted_payload',
        'idempotency_key',
        'reviewed_by',
        'review_notes',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'extracted_payload' => 'array',
            'reviewed_at'       => 'datetime',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function auditRuns(): HasMany
    {
        return $this->hasMany(AuditRun::class);
    }

    public function latestAuditRun(): HasOne
    {
        return $this->hasOne(AuditRun::class)->latestOfMany();
    }
}
