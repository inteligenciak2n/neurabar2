<?php

namespace App\Actions\NotaFlows;

use App\Enums\FiscalNoteCancelamentoEstado;
use App\Enums\FiscalNoteEstado;
use App\Enums\NotaFlowsWebhookEstado;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsNotasApi;
use App\Support\OperationalConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sincroniza uma `FiscalNote` com a verdade do provedor (T6.5, D5, D7, D8, D9).
 *
 * O HTTP ao provedor acontece sempre fora da transação; a aplicação do estado
 * é feita sob `lockForUpdate` com transições monotônicas (nunca regride).
 */
final class SincronizarFiscalNoteAction
{
    public function __construct(
        private readonly NotaFlowsCredencialResolver $credencialResolver,
        private readonly NotaFlowsNotasApi $notasApi,
    ) {}

    public function execute(string $referencia, string $origem): ?FiscalNote
    {
        /** @var Venue $venue */
        $venue = app('tenant');

        $nota = FiscalNote::query()
            ->where('venue_id', $venue->id)
            ->where('referencia', $referencia)
            ->first();

        if ($nota === null) {
            return null;
        }

        $principal = $this->credencialResolver->principalDoVenue($venue);
        $resultado = $this->notasApi->consultar($principal, $referencia);

        return DB::connection(OperationalConnection::current())->transaction(
            function () use ($nota, $resultado, $origem, $venue): ?FiscalNote {
                $travada = FiscalNote::query()
                    ->whereKey($nota->id)
                    ->lockForUpdate()
                    ->first();

                if ($travada === null) {
                    return null;
                }

                return $this->aplicar($travada, $resultado, $origem, $venue);
            },
        );
    }

    /**
     * @param  array{referencia: string, estado: string, ambiente: ?string, chave_acesso: ?string, numero: ?int, protocolo: ?string, codigo_status: ?int, motivo: ?string, autorizada_em: ?string, cancelada_em: ?string, documento_xml: bool, documento_pdf: bool}  $resultado
     */
    private function aplicar(FiscalNote $nota, array $resultado, string $origem, Venue $venue): FiscalNote
    {
        $agora = now();
        $estadoAnterior = $nota->estado;
        $statusAnterior = $nota->status_provedor;
        $cancelamentoAnterior = $nota->cancelamento_estado?->value;
        $novoEstado = FiscalNoteEstado::doProvedor($resultado['estado']);

        $dados = [
            'sincronizada_em' => $agora,
            'sincronizacao_erro_codigo' => null,
        ];

        $estadoEfetivo = $estadoAnterior;
        $estadoMudou = false;
        $cancelamentoConfirmado = false;

        if ($novoEstado === null) {
            $dados['sincronizacao_erro_codigo'] = 'estado_provedor_desconhecido';
        } elseif ($novoEstado === $estadoAnterior) {
            $dados['status_provedor'] = mb_substr($resultado['estado'], 0, 30);
            $dados += $this->camposFiscais($resultado);

            if ($novoEstado === FiscalNoteEstado::Cancelada) {
                $cancelamentoConfirmado = $this->confirmarCancelamento($nota, $dados);
            }
        } elseif ($novoEstado->ranque() > $estadoAnterior->ranque()) {
            $dados['estado'] = $novoEstado;
            $dados['status_provedor'] = mb_substr($resultado['estado'], 0, 30);
            $dados += $this->camposFiscais($resultado);
            $estadoEfetivo = $novoEstado;
            $estadoMudou = true;

            if ($novoEstado === FiscalNoteEstado::Cancelada) {
                $cancelamentoConfirmado = $this->confirmarCancelamento($nota, $dados);
            }
        } elseif ($novoEstado->ranque() === $estadoAnterior->ranque()) {
            Log::critical('notaflows.sincronizacao.conflito_terminal', [
                'fiscal_note_id' => (string) $nota->id,
                'venue_id' => (string) $venue->id,
                'estado_local' => $estadoAnterior->value,
                'estado_provedor' => $novoEstado->value,
            ]);
        }

        $dados += $this->agendamento($nota, $estadoEfetivo, $estadoMudou, $agora, $venue);

        $nota->forceFill($dados)->save();
        $nota->refresh();

        AuditLogger::record('fiscal_note.sincronizada', $nota, [
            'estado' => $estadoAnterior->value,
            'status_provedor' => $statusAnterior,
        ], [
            'estado' => $nota->estado?->value,
            'status_provedor' => $nota->status_provedor,
        ]);

        if ($cancelamentoConfirmado) {
            AuditLogger::record('notaflows.nfce.cancelamento_confirmado', $nota, [
                'cancelamento_estado' => $cancelamentoAnterior,
                'estado' => $estadoAnterior->value,
            ], [
                'cancelamento_estado' => $nota->cancelamento_estado?->value,
                'estado' => $nota->estado?->value,
            ]);
        }

        Log::info('notaflows.sincronizacao', [
            'fiscal_note_id' => (string) $nota->id,
            'venue_id' => (string) $venue->id,
            'origem' => $origem,
            'estado_anterior' => $estadoAnterior->value,
            'estado_novo' => $nota->estado?->value,
        ]);

        return $nota;
    }

    /**
     * Marca o cancelamento local como confirmado quando o provedor reporta
     * `cancelada` para uma nota com cancelamento pendente (D7a).
     *
     * @param  array<string, mixed>  $dados
     */
    private function confirmarCancelamento(FiscalNote $nota, array &$dados): bool
    {
        if ($nota->cancelamento_estado?->pendente() !== true) {
            return false;
        }

        $dados['cancelamento_estado'] = FiscalNoteCancelamentoEstado::Confirmado;
        $dados['cancelamento_motivo_codigo'] = null;
        $dados['cancelamento_motivo_detalhe'] = null;

        return true;
    }

    /**
     * @param  array{referencia: string, estado: string, ambiente: ?string, chave_acesso: ?string, numero: ?int, protocolo: ?string, codigo_status: ?int, motivo: ?string, autorizada_em: ?string, cancelada_em: ?string, documento_xml: bool, documento_pdf: bool}  $resultado
     * @return array<string, mixed>
     */
    private function camposFiscais(array $resultado): array
    {
        return [
            'chave_acesso' => $resultado['chave_acesso'],
            'numero' => $resultado['numero'],
            'protocolo' => $resultado['protocolo'],
            'codigo_status' => $resultado['codigo_status'],
            'motivo_provedor' => $resultado['motivo'] !== null ? mb_substr($resultado['motivo'], 0, 500) : null,
            'autorizada_em' => $resultado['autorizada_em'],
            'cancelada_em' => $resultado['cancelada_em'],
            'documento_xml' => $resultado['documento_xml'],
            'documento_pdf' => $resultado['documento_pdf'],
            'ambiente' => $resultado['ambiente'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function agendamento(
        FiscalNote $nota,
        FiscalNoteEstado $estadoEfetivo,
        bool $estadoMudou,
        Carbon $agora,
        Venue $venue,
    ): array {
        if ($estadoEfetivo === FiscalNoteEstado::Autorizada
            && $nota->cancelamento_estado?->pendente() === true) {
            return $this->agendamentoCancelamento($nota, $estadoMudou, $agora);
        }

        if ($estadoEfetivo->terminalDoProvedor()) {
            return [
                'proxima_sincronizacao_em' => null,
                'tentativas_sync' => 0,
                'sincronizacao_expirada_em' => null,
            ];
        }

        $vidaMaxima = (int) config('notaflows.sincronizacao.vida_maxima_segundos', 604800);
        $expirada = $nota->sincronizacao_expirada_em !== null;

        if (! $expirada && $nota->enviada_em !== null) {
            $expirada = $agora->greaterThan($nota->enviada_em->copy()->addSeconds($vidaMaxima));
        }

        if ($expirada) {
            return [
                'sincronizacao_expirada_em' => $nota->sincronizacao_expirada_em ?? $agora,
                'proxima_sincronizacao_em' => null,
            ];
        }

        $tentativas = $estadoMudou ? 0 : ((int) $nota->tentativas_sync) + 1;
        $base = max(1, (int) config('notaflows.sincronizacao.intervalo_base', 60));
        $teto = $this->tetoPara($estadoEfetivo, $this->webhookAtivo($venue->id));
        $intervalo = (int) min($base * (2 ** $tentativas), $teto);

        return [
            'tentativas_sync' => $tentativas,
            'proxima_sincronizacao_em' => $agora->copy()->addSeconds($intervalo),
        ];
    }

    /**
     * Agenda o polling de uma nota autorizada com cancelamento pendente (D7b).
     *
     * @return array<string, mixed>
     */
    private function agendamentoCancelamento(FiscalNote $nota, bool $estadoMudou, Carbon $agora): array
    {
        $solicitadaEm = $nota->cancelamento_solicitada_em;
        $vidaMaxima = max(1, (int) config('notaflows.cancelamento.vida_maxima_segundos', 86400));

        if ($solicitadaEm !== null && $agora->greaterThan($solicitadaEm->copy()->addSeconds($vidaMaxima))) {
            return [
                'cancelamento_estado' => FiscalNoteCancelamentoEstado::Expirado,
                'proxima_sincronizacao_em' => null,
                'tentativas_sync' => 0,
            ];
        }

        $tentativas = $estadoMudou ? 0 : ((int) $nota->tentativas_sync) + 1;
        $base = max(1, (int) config('notaflows.cancelamento.intervalo_base', 15));
        $teto = max($base, (int) config('notaflows.cancelamento.teto_intervalo', 300));
        $intervalo = (int) min($base * (2 ** $tentativas), $teto);

        return [
            'tentativas_sync' => $tentativas,
            'proxima_sincronizacao_em' => $agora->copy()->addSeconds($intervalo),
        ];
    }

    private function tetoPara(FiscalNoteEstado $estado, bool $webhookAtivo): int
    {
        return match ($estado) {
            FiscalNoteEstado::EmContingencia => (int) config('notaflows.sincronizacao.teto_contingencia', 1800),
            FiscalNoteEstado::Indeterminada => (int) config('notaflows.sincronizacao.teto_indeterminada', 3600),
            default => $webhookAtivo
                ? (int) config('notaflows.sincronizacao.teto_com_webhook', 3600)
                : (int) config('notaflows.sincronizacao.teto_sem_webhook', 300),
        };
    }

    private function webhookAtivo(string $venueId): bool
    {
        return NotaFlowsOrganizacao::query()
            ->where('venue_id', $venueId)
            ->where('webhook_estado', NotaFlowsWebhookEstado::Ativo->value)
            ->exists();
    }
}
