<?php

namespace App\Http\Resources;

use App\Enums\FiscalNoteCancelamentoEstado;
use App\Enums\FiscalNoteEstado;
use App\Models\Fiscal\FiscalNote;
use App\Support\NotaFlows\MotivoGateProducao;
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

        $prazoAvisoMinutos = max(1, (int) config('notaflows.cancelamento.prazo_aviso_minutos', 30));
        $prazoAvisoAte = $this->autorizada_em?->copy()->addMinutes($prazoAvisoMinutos);
        $mensagemCancelamento = null;

        if ($this->cancelamento_motivo_codigo !== null) {
            $mensagemCancelamento = in_array($this->cancelamento_motivo_codigo, NotaFlowsMensagensEmissao::CODIGOS, true)
                ? NotaFlowsMensagensEmissao::paraCodigo($this->cancelamento_motivo_codigo)
                : NotaFlowsMensagensEmissao::paraCodigo('cancelamento_recusado');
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
            'documento_consumidor_mascarado' => $this->documentoConsumidorMascarado(),
            'referencia' => $this->referencia,
            'ambiente' => $this->ambiente,
            'numero' => $this->numero,
            'chave_acesso' => $this->chave_acesso,
            'protocolo' => $this->protocolo,
            'motivo_provedor' => $this->motivo_provedor,
            'gate_producao' => $this->estado === FiscalNoteEstado::Erro && $this->ambiente === 'producao'
                ? MotivoGateProducao::classificar($this->motivo_provedor)
                : null,
            'autorizada_em' => $this->autorizada_em?->toIso8601String(),
            'cancelada_em' => $this->cancelada_em?->toIso8601String(),
            'documentos' => [
                'xml' => (bool) $this->documento_xml,
                'pdf' => (bool) $this->documento_pdf,
            ],
            'sincronizacao_expirada' => $this->sincronizacao_expirada_em !== null,
            'cancelamento' => [
                'estado' => $this->cancelamento_estado?->value,
                'tentativa' => (int) $this->cancelamento_tentativa,
                'solicitada_em' => $this->cancelamento_solicitada_em?->toIso8601String(),
                'motivo_codigo' => $this->cancelamento_motivo_codigo,
                'motivo' => $this->cancelamento_motivo_detalhe,
                'mensagem' => $mensagemCancelamento,
                'prazo_aviso_ate' => $prazoAvisoAte?->toIso8601String(),
                'prazo_aviso_vencido' => $prazoAvisoAte !== null && now()->greaterThan($prazoAvisoAte),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'acoes' => [
                'reenviar' => $this->estado->podeReenviar($this->motivo_codigo),
                'reemitir' => $this->estado->podeReemitir()
                    && ($this->referencia === null || $this->estado === FiscalNoteEstado::Rejeitada),
                'editar_documento' => $this->podeEditarDocumento(),
                'sincronizar' => $this->podeSincronizarManual() && $this->referencia !== null,
                'cancelar' => $this->estado->podeCancelar()
                    && $this->referencia !== null
                    && $this->cancelamento_estado !== FiscalNoteCancelamentoEstado::Solicitado,
                'baixar' => ($this->documento_xml || $this->documento_pdf)
                    && in_array($this->estado, [
                        FiscalNoteEstado::Autorizada,
                        FiscalNoteEstado::Cancelada,
                        FiscalNoteEstado::EmContingencia,
                    ], true),
            ],
        ];
    }

    /**
     * Máscara do documento do consumidor (D7): nunca expõe o número completo.
     */
    private function documentoConsumidorMascarado(): ?string
    {
        $documento = $this->attendance?->customer_document;

        if (! is_string($documento)) {
            return null;
        }

        return match (strlen($documento)) {
            11 => sprintf('***.%s.%s-**', substr($documento, 3, 3), substr($documento, 6, 3)),
            14 => sprintf('**.***.%s/%s-**', substr($documento, 5, 3), substr($documento, 8, 4)),
            default => null,
        };
    }

    private function podeEditarDocumento(): bool
    {
        if ($this->estado !== FiscalNoteEstado::Rejeitada || $this->attendance === null) {
            return false;
        }

        $notas = $this->attendance->relationLoaded('fiscalNotes')
            ? $this->attendance->fiscalNotes
            : FiscalNote::query()->where('attendance_id', $this->attendance_id)->get();

        if ((int) $notas->max('tentativa') !== (int) $this->tentativa) {
            return false;
        }

        $notaId = (string) $this->id;

        return ! $notas->contains(static fn (FiscalNote $existente): bool => (string) $existente->id !== $notaId
            && $existente->estado->viva());
    }
}
