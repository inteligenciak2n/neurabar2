<?php

namespace App\Http\Controllers\Platform;

use App\Actions\NotaFlows\AcompanharTransferenciaNotaFlowsAction;
use App\Actions\NotaFlows\EncerrarVinculoNotaFlowsAction;
use App\Actions\NotaFlows\ProvisionarOrganizacaoNotaFlowsAction;
use App\Actions\NotaFlows\ReconciliarOrganizacoesNotaFlowsAction;
use App\Actions\NotaFlows\RotacionarCredencialNotaFlowsAction;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\ProfileEnum;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\ProvisionarNotaFlowsRequest;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Corporation;
use App\Models\Tenant\Venue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VenueNotaFlowsController extends Controller
{
    public function show(Request $request, Corporation $corporation, Venue $venue): Response
    {
        $this->ensureVenueBelongsToCorporation($corporation, $venue);

        $vinculo = NotaFlowsOrganizacao::query()
            ->where('venue_id', $venue->id)
            ->first();

        $transferencia = NotaFlowsTransferencia::query()
            ->where('venue_id', $venue->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $podeAgir = $request->user()?->profile === ProfileEnum::SuperAdmin;
        $estado = $vinculo?->estado;
        $propriedadesTransferencia = $this->propsDaTransferencia($transferencia);

        return Inertia::render('Platform/Corporations/Venues/NotaFlows/Show', array_merge(
            [
                'corporation' => $corporation->only(['id', 'name']),
                'venue' => $venue->only(['id', 'name']),
            ],
            $this->propsDoVinculo($vinculo),
            [
                'transferencia' => $propriedadesTransferencia,
                'pode_provisionar' => $podeAgir
                    && ($estado === null || in_array($estado, [NotaFlowsVinculoEstado::Pendente, NotaFlowsVinculoEstado::OrganizacaoCriada], true)),
                'pode_rotacionar' => $podeAgir && $estado === NotaFlowsVinculoEstado::Ativo,
                'pode_encerrar' => $podeAgir
                    && $vinculo !== null
                    && $estado !== NotaFlowsVinculoEstado::Encerrado
                    && $vinculo->organizacao_uuid !== null,
                'pode_verificar_transferencia' => $podeAgir
                    && $propriedadesTransferencia !== null
                    && $propriedadesTransferencia['aberta'],
            ],
        ));
    }

    public function provisionar(
        ProvisionarNotaFlowsRequest $request,
        Corporation $corporation,
        Venue $venue,
        ProvisionarOrganizacaoNotaFlowsAction $action,
    ): RedirectResponse {
        $this->ensureVenueBelongsToCorporation($corporation, $venue);

        $validated = $request->validated();
        $usuarioInicial = null;

        if (($validated['usuario_nome'] ?? null) !== null || ($validated['usuario_email'] ?? null) !== null) {
            $usuarioInicial = [
                'nome' => (string) ($validated['usuario_nome'] ?? ''),
                'email' => (string) ($validated['usuario_email'] ?? ''),
            ];
        }

        try {
            $action->execute($venue, $usuarioInicial);
        } catch (NotaFlowsProvisionamentoException $e) {
            if ($e->codigo() === 'organizacao_em_transferencia') {
                return back()->with('success', 'NotaFlows transfer request is in progress.');
            }

            return $this->falhar($e);
        } catch (NotaFlowsException $e) {
            return $this->falhar($e);
        }

        return back()->with('success', 'NotaFlows link provisioned successfully.');
    }

    public function verificarTransferencia(
        Corporation $corporation,
        Venue $venue,
        AcompanharTransferenciaNotaFlowsAction $action,
    ): RedirectResponse {
        $this->ensureVenueBelongsToCorporation($corporation, $venue);

        $transferencia = NotaFlowsTransferencia::query()
            ->where('venue_id', $venue->id)
            ->whereNotNull('venue_aberta_id')
            ->first();

        if ($transferencia === null) {
            return back()
                ->with('error', 'NotaFlows transfer request was not found.')
                ->with('error_codigo', 'transferencia_inexistente');
        }

        try {
            $action->execute($transferencia, 5);
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e);
        }

        return back()->with('success', 'NotaFlows transfer request updated.');
    }

    public function rotacionar(
        Corporation $corporation,
        Venue $venue,
        RotacionarCredencialNotaFlowsAction $action,
    ): RedirectResponse {
        $this->ensureVenueBelongsToCorporation($corporation, $venue);

        try {
            $action->execute($venue);
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e);
        }

        return back()->with('success', 'NotaFlows credential rotated successfully.');
    }

    public function encerrar(
        Corporation $corporation,
        Venue $venue,
        EncerrarVinculoNotaFlowsAction $action,
    ): RedirectResponse {
        $this->ensureVenueBelongsToCorporation($corporation, $venue);

        try {
            $action->execute($venue);
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e);
        }

        return back()->with('success', 'NotaFlows link closed successfully.');
    }

    public function reconciliar(ReconciliarOrganizacoesNotaFlowsAction $action): RedirectResponse
    {
        try {
            $resultado = $action->execute();
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e);
        }

        $mensagem = sprintf(
            'Reconciliation finished: %d updated, %d divergences.',
            $resultado['atualizadas'],
            count($resultado['divergencias']),
        );

        return back()->with('success', $mensagem);
    }

    /**
     * @return array<string, mixed>
     */
    private function propsDoVinculo(?NotaFlowsOrganizacao $vinculo): array
    {
        return [
            'estado' => $vinculo?->estado?->value,
            'estado_remoto' => $vinculo?->estado_remoto,
            'organizacao_uuid' => $vinculo?->organizacao_uuid,
            'credencial_client_id' => $vinculo?->credencial_client_id,
            'escopos' => $vinculo?->escopos ?? [],
            'credencial_rotacionada_em' => $vinculo?->credencial_rotacionada_em?->toIso8601String(),
            'ultima_reconciliacao_em' => $vinculo?->ultima_reconciliacao_em?->toIso8601String(),
            'ultimo_erro_codigo' => $vinculo?->ultimo_erro_codigo,
            'provisionado_em' => $vinculo?->provisionado_em?->toIso8601String(),
            'encerrado_em' => $vinculo?->encerrado_em?->toIso8601String(),
        ];
    }

    /**
     * Props do último pedido de transferência do venue, sem documento, uuid ou chave (T9.8).
     *
     * @return array{estado: string, motivo_recusa: ?string, expira_em: ?string, ultima_consulta_em: ?string, proxima_consulta_em: ?string, ultimo_erro_codigo: ?string, tentativa: int, aberta: bool, retomada: bool}|null
     */
    private function propsDaTransferencia(?NotaFlowsTransferencia $transferencia): ?array
    {
        if ($transferencia === null) {
            return null;
        }

        return [
            'estado' => $transferencia->estado->value,
            'motivo_recusa' => $transferencia->motivo_recusa,
            'expira_em' => $transferencia->expira_em?->toIso8601String(),
            'ultima_consulta_em' => $transferencia->ultima_consulta_em?->toIso8601String(),
            'proxima_consulta_em' => $transferencia->proxima_consulta_em?->toIso8601String(),
            'ultimo_erro_codigo' => $transferencia->ultimo_erro_codigo,
            'tentativa' => (int) $transferencia->tentativa,
            'aberta' => $transferencia->venue_aberta_id !== null,
            'retomada' => $transferencia->retomada_em !== null,
        ];
    }

    private function falhar(NotaFlowsProvisionamentoException|NotaFlowsException $e): RedirectResponse
    {
        $codigo = $e->codigo() ?? 'erro_desconhecido';

        $mensagens = [
            'venue_inativo' => 'Venue is inactive.',
            'venue_sem_documento' => 'Venue document is missing.',
            'documento_invalido' => 'Venue document is invalid.',
            'usuario_inicial_ausente' => 'Initial user is missing.',
            'provisionamento_em_andamento' => 'Provisioning is already in progress.',
            'vinculo_em_estado_invalido' => 'NotaFlows link is in an invalid state.',
            'vinculo_inexistente' => 'NotaFlows link was not found.',
            'credencial_irrecuperavel' => 'NotaFlows credential could not be recovered.',
            'credencial_resposta_invalida' => 'NotaFlows credential response was invalid.',
            'organizacao_resposta_invalida' => 'NotaFlows organization response was invalid.',
            'organizacao_nao_ativa' => 'NotaFlows organization is not active.',
            'revendedor_suspenso' => 'NotaFlows reseller suspended.',
            'revendedor_encerrado' => 'NotaFlows reseller closed.',
            'vinculo_sem_escopo' => 'NotaFlows link lacks the required scope; re-provision the organization link.',
            'email_dominio_do_representante' => 'The initial user e-mail uses the reseller domain; provide the venue holder e-mail.',
            'organizacao_nao_resolvida' => 'NotaFlows organization could not be resolved after the transfer.',
            'transferencia_indisponivel' => 'NotaFlows transfer is unavailable.',
        ];

        return back()
            ->with('error', $mensagens[$codigo] ?? 'NotaFlows request failed.')
            ->with('error_codigo', $codigo);
    }

    private function ensureVenueBelongsToCorporation(Corporation $corporation, Venue $venue): void
    {
        if ($venue->corporation_id !== $corporation->id) {
            abort(404);
        }
    }
}
