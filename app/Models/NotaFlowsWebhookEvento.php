<?php

namespace App\Models;

use App\Enums\NotaFlowsWebhookEventoStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Entrega de webhook persistida na conexão saas (T6.2, D13).
 *
 * O corpo cru nunca é persistido: só o mínimo (evento, referencia, dados
 * mínimos) para o job reconsultar o provedor.
 */
class NotaFlowsWebhookEvento extends Model
{
    use HasUuids;

    protected $connection = 'saas';

    protected $table = 'notaflows_webhook_eventos';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'status' => NotaFlowsWebhookEventoStatus::class,
            'dados_minimos' => 'array',
            'tentativas' => 'integer',
            'recebido_em' => 'datetime',
            'processado_em' => 'datetime',
        ];
    }
}
