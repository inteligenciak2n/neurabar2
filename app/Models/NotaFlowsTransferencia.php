<?php

namespace App\Models;

use App\Enums\NotaFlowsTransferenciaEstado;
use App\Models\Tenant\Venue;
use Carbon\CarbonInterface;
use Database\Factories\NotaFlowsTransferenciaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pedido de transferência de organização existente (D2/D4).
 */
class NotaFlowsTransferencia extends Model
{
    /** @use HasFactory<NotaFlowsTransferenciaFactory> */
    use HasFactory;

    use HasUuids;

    protected $connection = 'saas';

    protected $table = 'notaflows_transferencias';

    protected $fillable = [
        'venue_id',
        'venue_aberta_id',
        'documento',
        'tentativa',
        'chave_idempotencia',
        'transferencia_uuid',
        'estado',
        'escopos',
        'motivo_recusa',
        'expira_em',
        'solicitada_em',
        'encerrada_em',
        'retomada_em',
        'ultimo_erro_codigo',
        'falhas_consecutivas',
        'ultima_consulta_em',
        'proxima_consulta_em',
        'webhook_habilitado',
    ];

    protected $hidden = [
        'webhook_segredo',
    ];

    protected function casts(): array
    {
        return [
            'estado' => NotaFlowsTransferenciaEstado::class,
            'escopos' => 'array',
            'tentativa' => 'integer',
            'falhas_consecutivas' => 'integer',
            'expira_em' => 'datetime',
            'solicitada_em' => 'datetime',
            'encerrada_em' => 'datetime',
            'retomada_em' => 'datetime',
            'ultima_consulta_em' => 'datetime',
            'proxima_consulta_em' => 'datetime',
            'webhook_habilitado' => 'boolean',
            'webhook_segredo' => 'encrypted',
        ];
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    public function scopeAbertas(Builder $q): Builder
    {
        return $q->whereNotNull('venue_aberta_id');
    }

    public function scopeDevidas(Builder $q, CarbonInterface $agora): Builder
    {
        return $q->abertas()->where(function (Builder $query) use ($agora): void {
            $query->whereNull('proxima_consulta_em')
                ->orWhere('proxima_consulta_em', '<=', $agora);
        });
    }
}
