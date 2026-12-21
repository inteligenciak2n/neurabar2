<?php

namespace App\Http\Controllers\Platform;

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

        $podeAgir = $request->user()?->profile === ProfileEnum::SuperAdmin;
        $estado = $vinculo?->estado;

        return Inertia::render('Platform/Corporations/Venues/NotaFlows/Show', array_merge(
            [
                'corporation' => $corporation->only(['id', 'name']),
                'venue' => $venue->only(['id', 'name']),
            ],
            $this->propsDoVinculo($vinculo),
            [
                'pode_provisionar' => $podeAgir
                    && ($estado === null || in_array($estado, [NotaFlowsVinculoEstado::Pendente, NotaFlowsVinculoEstado::OrganizacaoCriada], true)),
                'pode_rotacionar' => $podeAgir && $estado === NotaFlowsVinculoEstado::Ativo,
                'pode_encerrar' => $podeAgir
                    && $vinculo !== null
                    && $estado !== NotaFlowsVinculoEstado::Encerrado
                    && $vinculo->organizacao_uuid !== null,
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
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e);
        }

        return back()->with('success', 'NotaFlows link provisioned successfully.');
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
