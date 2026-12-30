<?php

namespace App\Models\Orders;

use App\Concerns\BelongsToVenue;
use App\Enums\AttendanceStatus;
use App\Models\Concerns\HasOperationalConnection;
use App\Models\Fiscal\FiscalNote;
use App\Models\Payment\Payment;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class Attendance extends Model
{
    use BelongsToVenue;
    use HasFactory;
    use HasOperationalConnection;
    use HasUuids;

    protected $fillable = [
        'venue_id',
        'service_location_id',
        'attendance_channel_id',
        'tab_id',
        'customer_identifier',
        'customer_document',
        'venue_customer_id',
        'code',
        'status',
        'party_size',
        'notes',
        'created_by',
        'claimed_by_user_id',
        'closed_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'customer_document',
    ];

    protected function casts(): array
    {
        return [
            'party_size' => 'integer',
            'closed_at' => 'datetime',
            'status' => AttendanceStatus::class,
        ];
    }

    /** Printed tab card codes are compared case-insensitively, so they are stored trimmed and upper-cased. */
    public static function normalizeCode(?string $code): ?string
    {
        $code = strtoupper(trim((string) $code));

        return $code === '' ? null : $code;
    }

    protected function code(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => self::normalizeCode($value));
    }

    /**
     * Consumer tax id (CPF/CNPJ) stored as digits only; empty input becomes null (D1, D2).
     */
    protected function customerDocument(): Attribute
    {
        return Attribute::set(function (?string $value): ?string {
            $digits = preg_replace('/\D/', '', (string) $value);

            return $digits === '' ? null : $digits;
        });
    }

    public function attendanceChannel(): BelongsTo
    {
        return $this->belongsTo(AttendanceChannel::class);
    }

    public function tab(): BelongsTo
    {
        return $this->belongsTo(Tab::class);
    }

    public function serviceLocation(): BelongsTo
    {
        return $this->belongsTo(ServiceLocation::class);
    }

    public function venueCustomer(): BelongsTo
    {
        return $this->belongsTo(VenueCustomer::class);
    }

    public function deliveryAddress(): HasOne
    {
        return $this->hasOne(AttendanceDeliveryAddress::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function claimedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by_user_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    public function deliveryOrder(): HasOne
    {
        return $this->hasOne(DeliveryOrder::class);
    }

    public function fiscalNotes(): HasMany
    {
        return $this->hasMany(FiscalNote::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', AttendanceStatus::Open);
    }

    public function scopeClosed(Builder $query): Builder
    {
        return $query->where('status', AttendanceStatus::Closed);
    }

    public function hasTab(): bool
    {
        return $this->tab_id !== null || filled($this->code);
    }

    public function needsTabLink(): bool
    {
        return ! $this->hasTab();
    }

    public function tabLabel(): ?string
    {
        $code = $this->tab?->code ?? $this->code;

        return filled($code) ? (string) $code : null;
    }

    /**
     * Open attendances that share this table, including this one.
     *
     * @return Collection<int, self>
     */
    public function openTableAttendances()
    {
        if ($this->service_location_id === null) {
            return static::query()->open()->whereKey($this->id)->get();
        }

        return static::query()
            ->open()
            ->where('venue_id', $this->venue_id)
            ->where('service_location_id', $this->service_location_id)
            ->with('tab:id,code')
            ->get()
            ->sortBy(fn (self $item): string => (string) ($item->tab?->code ?? $item->code ?? ''), SORT_NATURAL)
            ->values();
    }

    /**
     * Open table attendances plus paid companions while the table is still open.
     *
     * @return Collection<int, self>
     */
    public function tableAttendancesForBilling()
    {
        if ($this->service_location_id === null) {
            return static::query()->whereKey($this->id)->get();
        }

        $open = static::query()
            ->open()
            ->where('venue_id', $this->venue_id)
            ->where('service_location_id', $this->service_location_id)
            ->with(['tab:id,code', 'payment.paymentItems'])
            ->get();

        $paid = $open->isEmpty()
            ? static::query()->whereKey($this->id)->with(['tab:id,code', 'payment.paymentItems'])->get()
            : static::query()
                ->closed()
                ->where('venue_id', $this->venue_id)
                ->where('service_location_id', $this->service_location_id)
                ->whereHas('payment')
                ->where('closed_at', '>=', $open->min('created_at'))
                ->with(['tab:id,code', 'payment.paymentItems'])
                ->get();

        return $open
            ->concat($paid)
            ->unique('id')
            ->sortBy(fn (self $item): string => (string) ($item->tab?->code ?? $item->code ?? ''), SORT_NATURAL)
            ->values();
    }

    public function scopeNeedingTabLink(Builder $query): Builder
    {
        return $query
            ->whereNull('tab_id')
            ->where(function (Builder $codeQuery): void {
                $codeQuery->whereNull('code')->orWhere('code', '');
            });
    }
}
