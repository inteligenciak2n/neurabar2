<?php

namespace App\Models\Settings;

use App\Concerns\BelongsToVenue;
use App\Models\Concerns\HasOperationalConnection;
use Database\Factories\Settings\CoverChargeOptionFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CoverChargeOption extends Model
{
    use BelongsToVenue;
    use HasFactory;
    use HasOperationalConnection;
    use HasUuids;

    /** @var list<string> */
    public const SUGGESTED_NAMES = [
        'Homem',
        'Mulher',
        'Criança',
        'Idoso',
        'Isento',
    ];

    protected $fillable = [
        'venue_id',
        'name',
        'amount',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    protected static function newFactory(): CoverChargeOptionFactory
    {
        return CoverChargeOptionFactory::new();
    }
}
