<?php

namespace App\Http\Resources;

use App\Models\Fiscal\FiscalNote;
use App\Support\NotaFlows\NotaFlowsMensagensEmissao;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin FiscalNote */
class FiscalNoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $atendimento = $this->attendance;
        $codigoComanda = $atendimento?->code;

        if ($codigoComanda === null || trim((string) $codigoComanda) === '') {
            $numero = $atendimento?->orders?->first()?->order_number;
            $codigoComanda = $numero !== null ? (string) $numero : null;
        }

        return [
            'id' => (string) $this->id,
            'attendance_id' => (string) $this->attendance_id,
            'codigo_comanda' => $codigoComanda,
            'canal' => $this->canal->value,
            'tentativa' => (int) $this->tentativa,
            'estado' => $this->estado->value,
            'motivo_codigo' => $this->motivo_codigo,
            'mensagem' => $this->motivo_codigo !== null
                ? NotaFlowsMensagensEmissao::paraCodigo($this->motivo_codigo)
                : null,
            'motivo_detalhe' => $this->motivo_detalhe,
            'valor_total' => (string) $this->valor_total,
            'referencia' => $this->referencia,
            'ambiente' => $this->ambiente,
            'created_at' => $this->created_at?->toIso8601String(),
            'acoes' => [
                'reenviar' => $this->estado->podeReenviar($this->motivo_codigo),
                'reemitir' => $this->estado->podeReemitir() && $this->referencia === null,
            ],
        ];
    }
}
