<?php

namespace App\Models\Payment;

use App\Models\Concerns\HasOperationalConnection;
use App\Models\Orders\Attendance;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Payment extends Model
{
    use HasFactory;
    use HasOperationalConnection;
    use HasUuids;

    protected $fillable = [
        'attendance_id',
        'items_total',
        'cover_charge_total',
        'service_fee_total',
        'delivery_fee_total',
        'discount_amount',
        'discount_reason',
        'grand_total',
        'change_amount',
        'party_size',
        'apply_cover',
        'apply_service_fee',
        'cover_quantities',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'items_total' => 'decimal:2',
            'cover_charge_total' => 'decimal:2',
            'service_fee_total' => 'decimal:2',
            'delivery_fee_total' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'party_size' => 'integer',
            'apply_cover' => 'boolean',
            'apply_service_fee' => 'boolean',
            'cover_quantities' => 'array',
        ];
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function paymentItems(): HasMany
    {
        return $this->hasMany(PaymentItem::class);
    }

    public function paidAmount(): float
    {
        if ($this->relationLoaded('paymentItems')) {
            return round((float) $this->paymentItems->sum('amount'), 2);
        }

        return round((float) $this->paymentItems()->sum('amount'), 2);
    }

    public function remainingAmount(): float
    {
        return round(max((float) $this->grand_total - $this->paidAmount(), 0), 2);
    }

    public function isSettled(): bool
    {
        return $this->remainingAmount() <= 0.01;
    }

    public function scopeToday(Builder $query): Builder
    {
        return $query->whereDate('created_at', Carbon::today());
    }
}
