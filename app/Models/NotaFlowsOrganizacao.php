<?php

namespace App\Models;

use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\NotaFlowsWebhookEstado;
use App\Models\Tenant\Venue;
use Database\Factories\NotaFlowsOrganizacaoFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotaFlowsOrganizacao extends Model
{
    /** @use HasFactory<NotaFlowsOrganizacaoFactory> */
    use HasFactory;

    use HasUuids;

    protected $connection = 'saas';

    protected $table = 'notaflows_organizacoes';

    protected $fillable = [
        'venue_id',
        'estado',
        'organizacao_uuid',
        'estado_remoto',
        'escopos',
        'corpo_provisionamento',
        'tentativa_credencial',
        'tentativa_organizacao',
        'credencial_rotacionada_em',
        'rotacao_chave',
        'ultimo_erro_codigo',
        'ultima_reconciliacao_em',
        'provisionado_em',
        'encerrado_em',
        'webhook_estado',
        'webhook_tentativa',
    ];

    protected $hidden = [
        'credencial_secret',
        'webhook_segredo',
    ];

    protected function casts(): array
    {
        return [
            'estado' => NotaFlowsVinculoEstado::class,
            'escopos' => 'array',
            'corpo_provisionamento' => 'array',
            'credencial_secret' => 'encrypted',
            'credencial_rotacionada_em' => 'datetime',
            'ultima_reconciliacao_em' => 'datetime',
            'provisionado_em' => 'datetime',
            'encerrado_em' => 'datetime',
            'tentativa_credencial' => 'integer',
            'tentativa_organizacao' => 'integer',
            'webhook_estado' => NotaFlowsWebhookEstado::class,
            'webhook_segredo' => 'encrypted',
            'webhook_tentativa' => 'integer',
            'webhook_registrado_em' => 'datetime',
            'webhook_verificado_em' => 'datetime',
            'webhook_ultima_entrega_em' => 'datetime',
            'proxima_sincronizacao_em' => 'datetime',
        ];
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    /**
     * Apaga a credencial local (D10), mantendo a linha como rastro.
     */
    public function limparCredencialLocal(): void
    {
        $this->forceFill([
            'credencial_client_id' => null,
            'credencial_secret' => null,
            'rotacao_chave' => null,
        ]);
    }
}
