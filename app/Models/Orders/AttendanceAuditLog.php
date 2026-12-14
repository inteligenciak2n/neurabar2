<?php

namespace App\Models\Orders;

use App\Concerns\BelongsToVenue;
use App\Models\Concerns\HasOperationalConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceAuditLog extends Model
{
    use BelongsToVenue;
    use HasOperationalConnection;
    use HasUuids;

    public const TYPE_ITEM_CANCELLED = 'item_cancelled';

    public const TYPE_ITEMS_MOVED_TAB = 'items_moved_tab';

    public const TYPE_ITEMS_MOVED_TABLE = 'items_moved_table';

    public const TYPE_TAB_TABLE_CHANGED = 'tab_table_changed';

    protected $fillable = [
        'venue_id',
        'attendance_id',
        'event_type',
        'location_label',
        'summary',
        'from_label',
        'to_label',
        'reason',
        'amount',
        'quantity',
        'performed_by',
        'performed_by_name',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'quantity' => 'integer',
        ];
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }
}
