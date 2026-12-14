<?php

namespace App\Models\Payment;

use App\Concerns\BelongsToVenue;
use App\Models\Concerns\HasOperationalConnection;
use App\Models\Orders\Attendance;
use App\Models\Settings\ServiceLocation;
use App\Models\User;
use Database\Factories\Payment\TableCreditEntryFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TableCreditEntry extends Model
{
    use BelongsToVenue;
    use HasFactory;
    use HasOperationalConnection;
    use HasUuids;

    public const TYPE_ISSUED = 'issued';

    public const TYPE_CONSUMED = 'consumed';

    protected $fillable = [
        'venue_id',
        'service_location_id',
        'attendance_id',
        'payment_id',
        'type',
        'amount',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    protected static function newFactory(): TableCreditEntryFactory
    {
        return TableCreditEntryFactory::new();
    }

    public function serviceLocation(): BelongsTo
    {
        return $this->belongsTo(ServiceLocation::class);
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
