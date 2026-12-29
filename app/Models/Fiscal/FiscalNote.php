<?php

namespace App\Models\Fiscal;

use App\Concerns\BelongsToVenue;
use App\Enums\CanalFiscal;
use App\Enums\FiscalNoteEstado;
use App\Models\Concerns\HasOperationalConnection;
use App\Models\Orders\Attendance;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tentativa de emissão de NFC-e de uma comanda (D2, RD11).
 *
 * Escrita só por Actions via forceFill; `$fillable` vazio impede escalada
 * de estado por mass assignment.
 */
class FiscalNote extends Model
{
    use BelongsToVenue;
    use HasFactory;
    use HasOperationalConnection;
    use HasUuids;

    public const NATUREZA_OPERACAO = 'VENDA';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado' => FiscalNoteEstado::class,
            'canal' => CanalFiscal::class,
            'payload' => 'array',
            'motivo_detalhe' => 'array',
            'valor_total' => 'decimal:2',
            'enviada_em' => 'datetime',
            'tentativa' => 'integer',
            'tentativas_envio' => 'integer',
            'numero' => 'integer',
            'codigo_status' => 'integer',
            'autorizada_em' => 'datetime',
            'cancelada_em' => 'datetime',
            'documento_xml' => 'boolean',
            'documento_pdf' => 'boolean',
            'sincronizada_em' => 'datetime',
            'proxima_sincronizacao_em' => 'datetime',
            'tentativas_sync' => 'integer',
            'sincronizacao_expirada_em' => 'datetime',
        ];
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }
}
