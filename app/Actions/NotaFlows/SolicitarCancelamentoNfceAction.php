<?php

namespace App\Actions\NotaFlows;

use App\Enums\FiscalNoteCancelamentoEstado;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\CancelamentoNfceNaoPermitidaException;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsCancelamentoApi;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Support\OperationalConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Solicita o cancelamento de uma NFC-e autorizada (T7.3, D2, D4, D8, D10, D12, D13).
 *
 * A decisão e cada gravação de estado correm sob `lockForUpdate` na conexão
 * operacional; o HTTP ao provedor acontece fora das duas transações.
 */
final class SolicitarCancelamentoNfceAction
{
    /**
     * Códigos estáveis de 403 que propagam o próprio código (D9).
     *
     * @var list<string>
     */
    private const CODIGOS_ACESSO_PROPAGADOS = [
        'acesso_negado',
        'revendedor_suspenso',
        'revendedor_encerrado',
        'vinculo_sem_escopo',
    ];

    /**
     * Códigos de 409 que indicam operação em andamento (transitório, D8).
     *
     * @var list<string>
     */
    private const CODIGOS_CONFLITO_EM_ANDAMENTO = [
        'operacao_em_andamento',
        'idempotencia_recurso_indisponivel',
    ];

    public function __construct(
        private readonly NotaFlowsCredencialResolver $credencialResolver,
        private readonly NotaFlowsCancelamentoApi $api,
        private readonly SincronizarFiscalNoteAction $sincronizar,
    ) {}

    public function execute(FiscalNote $nota, string $justificativa, string $usuarioId): FiscalNote
    {
        $justificativa = $this->validarJustificativa($justificativa);
        $tenant = app()->bound('tenant') ? app('tenant') : null;

        if ($tenant === null || (string) $nota->venue_id !== (string) $tenant->id) {
            throw new CancelamentoNfceNaoPermitidaException('nota_nao_cancelavel');
        }

        /** @var Venue $venue */
        $venue = $tenant;

        $decisao = $this->decidir($nota, $justificativa, $usuarioId);

        if ($decisao['noop'] === true) {
            return $decisao['nota'];
        }

        $referencia = $decisao['referencia'];
        $snapshot = $decisao['snapshot'];
        $tentativa = $decisao['tentativa'];

        try {
            $principal = $this->credencialResolver->principalDoVenue($venue);
        } catch (NotaFlowsProvisionamentoException) {
            $this->reverterSolicitando((string) $nota->id, $tentativa, $snapshot);

            throw new CancelamentoNfceNaoPermitidaException('vinculo_indisponivel');
        }

        try {
            $this->api->cancelar($principal, $referencia, $justificativa, $decisao['chave']);
        } catch (NotaFlowsException $e) {
            $this->tratarErroDoProvedor($e, $nota, $venue, $tentativa, $snapshot);
        }

        $this->marcarSolicitado((string) $nota->id, $tentativa);

        Log::info('notaflows.cancelamento.aceito', [
            'fiscal_note_id' => (string) $nota->id,
            'venue_id' => (string) $venue->id,
            'tentativa' => $tentativa,
        ]);

        try {
            $this->sincronizar->execute($referencia, 'cancelamento');
        } catch (NotaFlowsException|NotaFlowsProvisionamentoException $e) {
            Log::warning('notaflows.cancelamento.consulta_imediata_falhou', [
                'fiscal_note_id' => (string) $nota->id,
                'venue_id' => (string) $venue->id,
                'tentativa' => $tentativa,
                'codigo' => $e->codigo(),
            ]);
        }

        $atual = $this->notaAtual((string) $nota->id) ?? $nota->fresh();
        $this->atualizarDicaDoVinculo($venue, $atual);

        return $atual;
    }

    /**
     * @return array{noop: bool, nota: FiscalNote, referencia?: string, snapshot?: array<string, mixed>, tentativa?: int, chave?: string}
     */
    private function decidir(FiscalNote $nota, string $justificativa, string $usuarioId): array
    {
        return DB::connection(OperationalConnection::current())->transaction(
            function () use ($nota, $justificativa, $usuarioId): array {
                $travada = FiscalNote::query()
                    ->whereKey($nota->id)
                    ->lockForUpdate()
                    ->first();

                if ($travada === null) {
                    throw new CancelamentoNfceNaoPermitidaException('nota_nao_cancelavel');
                }

                $tenant = app()->bound('tenant') ? app('tenant') : null;

                if ($tenant === null || (string) $travada->venue_id !== (string) $tenant->id) {
                    throw new CancelamentoNfceNaoPermitidaException('nota_nao_cancelavel');
                }

                if ($travada->tipo !== 'nfce' || $travada->referencia === null) {
                    throw new CancelamentoNfceNaoPermitidaException('nota_nao_cancelavel');
                }

                if ($travada->estado === FiscalNoteEstado::Cancelada) {
                    throw new CancelamentoNfceNaoPermitidaException('nota_ja_cancelada');
                }

                if (! $travada->estado->podeCancelar()) {
                    throw new CancelamentoNfceNaoPermitidaException('nota_nao_cancelavel');
                }

                $estadoCancelamento = $travada->cancelamento_estado;

                if ($estadoCancelamento === FiscalNoteCancelamentoEstado::Confirmado) {
                    throw new CancelamentoNfceNaoPermitidaException('nota_ja_cancelada');
                }

                if ($estadoCancelamento === FiscalNoteCancelamentoEstado::Solicitado) {
                    return ['noop' => true, 'nota' => $travada];
                }

                if ($estadoCancelamento === FiscalNoteCancelamentoEstado::Solicitando) {
                    if (trim((string) $travada->cancelamento_justificativa) !== $justificativa) {
                        throw new CancelamentoNfceNaoPermitidaException('cancelamento_em_andamento');
                    }

                    $tentativa = max(1, (int) $travada->cancelamento_tentativa);
                } else {
                    $tentativa = ((int) $travada->cancelamento_tentativa) + 1;
                }

                $snapshot = $this->snapshot($travada);
                $chave = sprintf(
                    '%s:%s:cancel:%d',
                    $travada->venue_id,
                    $travada->id,
                    $tentativa,
                );

                $dados = [
                    'cancelamento_estado' => FiscalNoteCancelamentoEstado::Solicitando,
                    'cancelamento_tentativa' => $tentativa,
                    'cancelamento_chave_idempotencia' => $chave,
                    'cancelamento_justificativa' => $justificativa,
                    'cancelamento_solicitada_por' => $usuarioId,
                    'cancelamento_motivo_codigo' => null,
                    'cancelamento_motivo_detalhe' => null,
                ];

                if ($estadoCancelamento !== FiscalNoteCancelamentoEstado::Solicitando
                    || $travada->cancelamento_solicitada_em === null) {
                    $dados['cancelamento_solicitada_em'] = now();
                }

                $travada->forceFill($dados)->save();

                if ($estadoCancelamento !== FiscalNoteCancelamentoEstado::Solicitando) {
                    AuditLogger::record('notaflows.nfce.cancelamento_solicitado', $travada, [
                        'cancelamento_estado' => $estadoCancelamento?->value,
                        'cancelamento_tentativa' => (int) $snapshot['cancelamento_tentativa'],
                    ], [
                        'cancelamento_estado' => FiscalNoteCancelamentoEstado::Solicitando->value,
                        'cancelamento_tentativa' => $tentativa,
                        'justificativa_tamanho' => mb_strlen($justificativa),
                    ]);

                    Log::info('notaflows.cancelamento.solicitado', [
                        'fiscal_note_id' => (string) $travada->id,
                        'venue_id' => (string) $travada->venue_id,
                        'tentativa' => $tentativa,
                    ]);
                }

                return [
                    'noop' => false,
                    'nota' => $travada,
                    'referencia' => (string) $travada->referencia,
                    'snapshot' => $snapshot,
                    'tentativa' => $tentativa,
                    'chave' => $chave,
                ];
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(FiscalNote $nota): array
    {
        $colunas = [
            'cancelamento_estado',
            'cancelamento_tentativa',
            'cancelamento_chave_idempotencia',
            'cancelamento_justificativa',
            'cancelamento_solicitada_por',
            'cancelamento_solicitada_em',
            'cancelamento_motivo_codigo',
            'cancelamento_motivo_detalhe',
        ];

        $snapshot = [];

        foreach ($colunas as $coluna) {
            $snapshot[$coluna] = $nota->getRawOriginal($coluna);
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function reverterSolicitando(string $notaId, int $tentativa, array $snapshot): void
    {
        DB::connection(OperationalConnection::current())->transaction(
            function () use ($notaId, $tentativa, $snapshot): void {
                $travada = FiscalNote::query()
                    ->whereKey($notaId)
                    ->lockForUpdate()
                    ->first();

                if ($travada === null) {
                    return;
                }

                if ($travada->cancelamento_estado !== FiscalNoteCancelamentoEstado::Solicitando
                    || (int) $travada->cancelamento_tentativa !== $tentativa) {
                    return;
                }

                $travada->forceFill($snapshot)->save();
            },
        );
    }

    private function marcarSolicitado(string $notaId, int $tentativa): void
    {
        DB::connection(OperationalConnection::current())->transaction(
            function () use ($notaId, $tentativa): void {
                $travada = FiscalNote::query()
                    ->whereKey($notaId)
                    ->lockForUpdate()
                    ->first();

                if ($travada === null) {
                    return;
                }

                if ($travada->estado === FiscalNoteEstado::Cancelada
                    || $travada->cancelamento_estado === FiscalNoteCancelamentoEstado::Confirmado) {
                    return;
                }

                if ((int) $travada->cancelamento_tentativa !== $tentativa) {
                    return;
                }

                $travada->forceFill([
                    'cancelamento_estado' => FiscalNoteCancelamentoEstado::Solicitado,
                    'proxima_sincronizacao_em' => now(),
                    'tentativas_sync' => 0,
                    'sincronizacao_expirada_em' => null,
                ])->save();
            },
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function tratarErroDoProvedor(
        NotaFlowsException $e,
        FiscalNote $nota,
        Venue $venue,
        int $tentativa,
        array $snapshot,
    ): never {
        $contexto = [
            'fiscal_note_id' => (string) $nota->id,
            'venue_id' => (string) $venue->id,
            'tentativa' => $tentativa,
            'codigo' => $e->codigo(),
            'status' => $e->status(),
        ];

        if ($e instanceof NotaFlowsRequisicaoInvalidaException) {
            $this->reverterSolicitando((string) $nota->id, $tentativa, $snapshot);
            Log::warning('notaflows.cancelamento.requisicao_invalida', $contexto);

            throw new CancelamentoNfceNaoPermitidaException('provedor_indisponivel');
        }

        if ($e instanceof NotaFlowsConflitoException && $this->conflitoEmAndamento($e)) {
            Log::warning('notaflows.cancelamento.em_andamento', $contexto);

            throw new CancelamentoNfceNaoPermitidaException('cancelamento_em_andamento');
        }

        if ($e instanceof NotaFlowsValidacaoException
            || $e instanceof NotaFlowsAcessoNegadoException
            || $e instanceof NotaFlowsNaoEncontradoException
            || $e instanceof NotaFlowsConflitoException) {
            $codigo = $this->sanitizarCodigo($e->codigo());
            $detalhe = $e->detalhe();

            if ($detalhe !== null) {
                $detalhe = mb_substr($detalhe, 0, 500);
            }

            if ($detalhe === '') {
                $detalhe = null;
            }

            $this->marcarRecusado((string) $nota->id, $tentativa, $codigo, $detalhe);

            Log::info('notaflows.cancelamento.recusado', array_merge($contexto, [
                'motivo_codigo' => $codigo,
            ]));

            if ($e instanceof NotaFlowsAcessoNegadoException
                && in_array($codigo, self::CODIGOS_ACESSO_PROPAGADOS, true)) {
                throw new CancelamentoNfceNaoPermitidaException($codigo);
            }

            throw new CancelamentoNfceNaoPermitidaException('cancelamento_recusado');
        }

        // 401, 429, 5xx, conexão, protocolo ou conflito não classificado:
        // mantém `solicitando` para que a repetição use a mesma chave.
        Log::warning('notaflows.cancelamento.transitorio', $contexto);

        throw new CancelamentoNfceNaoPermitidaException('provedor_indisponivel');
    }

    private function marcarRecusado(string $notaId, int $tentativa, string $codigo, ?string $detalhe): void
    {
        DB::connection(OperationalConnection::current())->transaction(
            function () use ($notaId, $tentativa, $codigo, $detalhe): void {
                $travada = FiscalNote::query()
                    ->whereKey($notaId)
                    ->lockForUpdate()
                    ->first();

                if ($travada === null) {
                    return;
                }

                if ($travada->estado === FiscalNoteEstado::Cancelada
                    || $travada->cancelamento_estado === FiscalNoteCancelamentoEstado::Confirmado) {
                    return;
                }

                if ((int) $travada->cancelamento_tentativa !== $tentativa) {
                    return;
                }

                $anterior = $travada->cancelamento_estado?->value;

                $travada->forceFill([
                    'cancelamento_estado' => FiscalNoteCancelamentoEstado::Recusado,
                    'cancelamento_motivo_codigo' => $codigo,
                    'cancelamento_motivo_detalhe' => $detalhe,
                    'proxima_sincronizacao_em' => null,
                    'tentativas_sync' => 0,
                ])->save();

                AuditLogger::record('notaflows.nfce.cancelamento_recusado', $travada, [
                    'cancelamento_estado' => $anterior,
                ], [
                    'cancelamento_estado' => FiscalNoteCancelamentoEstado::Recusado->value,
                    'motivo_codigo' => $codigo,
                ]);
            },
        );
    }

    private function conflitoEmAndamento(NotaFlowsConflitoException $e): bool
    {
        return in_array($e->codigo(), self::CODIGOS_CONFLITO_EM_ANDAMENTO, true);
    }

    private function sanitizarCodigo(?string $codigo): string
    {
        $codigo = (string) $codigo;

        return preg_match('/^[a-z0-9_]{1,60}$/', $codigo) === 1 ? $codigo : 'desconhecido';
    }

    private function validarJustificativa(string $justificativa): string
    {
        $justificativa = trim($justificativa);
        $tamanho = mb_strlen($justificativa);

        if ($tamanho < 15 || $tamanho > 255 || preg_match('/[\r\n]/', $justificativa) === 1) {
            throw new InvalidArgumentException('Justificativa de cancelamento fora do contrato.');
        }

        return $justificativa;
    }

    private function notaAtual(string $notaId): ?FiscalNote
    {
        return FiscalNote::query()->whereKey($notaId)->first();
    }

    private function atualizarDicaDoVinculo(Venue $venue, ?FiscalNote $nota): void
    {
        $proxima = $nota?->proxima_sincronizacao_em;

        if ($proxima === null) {
            return;
        }

        NotaFlowsOrganizacao::query()
            ->where('venue_id', $venue->id)
            ->where(function ($query) use ($proxima): void {
                $query->whereNull('proxima_sincronizacao_em')
                    ->orWhere('proxima_sincronizacao_em', '>', $proxima);
            })
            ->update(['proxima_sincronizacao_em' => $proxima]);
    }
}
