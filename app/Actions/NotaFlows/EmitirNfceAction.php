<?php

namespace App\Actions\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoNfceBloqueadaException;
use App\Exceptions\NotaFlows\EmissaoReagendadaException;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConexaoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Orders\Attendance;
use App\Models\Orders\OrderItem;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsEmissaoApi;
use App\Support\NotaFlows\MontagemEmissao;
use App\Support\OperationalConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Executa uma tentativa de emissão idempotente (T5.5, D3, D4, D10, D12).
 *
 * Roda dentro do contexto do venue; nunca chama o provedor dentro de transação.
 */
final class EmitirNfceAction
{
    /**
     * @var list<string>
     */
    private const MOTIVOS_RETOMAVEIS = [
        'venue_fiscal_incompleto',
        'vinculo_indisponivel',
    ];

    /**
     * @var list<string>
     */
    private const CODIGOS_403 = [
        'emissao_bloqueada_por_inadimplencia',
        'teto_de_consumo_atingido',
        'revendedor_suspenso',
        'revendedor_encerrado',
        'requer_usuario',
        'vinculo_sem_escopo',
    ];

    public function __construct(
        private readonly MontarEmissaoNfceAction $montarEmissao,
        private readonly NotaFlowsCredencialResolver $credencialResolver,
        private readonly NotaFlowsEmissaoApi $emissaoApi,
    ) {}

    public function execute(string $fiscalNoteId): void
    {
        $nota = FiscalNote::query()->whereKey($fiscalNoteId)->first();

        if ($nota === null) {
            return;
        }

        if (! $this->elegivel($nota)) {
            return;
        }

        // Claim atômico (D4d): 0 linhas = outro worker já assumiu a nota.
        $afetadas = FiscalNote::query()
            ->whereKey($fiscalNoteId)
            ->where(function ($query): void {
                $query->whereIn('estado', [
                    FiscalNoteEstado::Aguardando->value,
                    FiscalNoteEstado::Falhou->value,
                    FiscalNoteEstado::BloqueadaProvedor->value,
                ])->orWhere(function ($bloqueada): void {
                    $bloqueada->where('estado', FiscalNoteEstado::Bloqueada->value)
                        ->whereIn('motivo_codigo', self::MOTIVOS_RETOMAVEIS);
                });
            })
            ->update([
                'estado' => FiscalNoteEstado::Enviando->value,
                'updated_at' => now(),
            ]);

        if ($afetadas === 0) {
            return;
        }

        $nota->refresh();

        if ($nota->payload === null) {
            $montagem = $this->montarPayload($nota);

            if ($montagem === null) {
                return;
            }

            try {
                DB::connection(OperationalConnection::current())->transaction(function () use ($nota, $montagem): void {
                    $this->gravarSnapshots($nota, $montagem);

                    $nota->forceFill([
                        'payload' => $montagem->payload,
                        'payload_hash' => $this->hashPayload($montagem->payload),
                        'valor_total' => $montagem->valorTotal,
                    ])->save();
                });
            } catch (Throwable $e) {
                $this->voltarAguardando($nota);
                $this->logEmissao('reagendada', $nota, 'persistencia_payload');
                throw $e;
            }

            $nota->refresh();
        }

        $payload = $nota->payload;

        if (! is_array($payload)) {
            $this->marcarBloqueada($nota, 'payload_adulterado');

            return;
        }

        $hashAtual = $this->hashPayload($payload);

        if (! is_string($nota->payload_hash) || ! hash_equals($nota->payload_hash, $hashAtual)) {
            $this->marcarBloqueada($nota, 'payload_adulterado');

            return;
        }

        $venue = $this->venueCorrente($nota);

        if (! $venue instanceof Venue) {
            $this->marcarBloqueada($nota, 'vinculo_indisponivel');

            return;
        }

        try {
            $principal = $this->credencialResolver->principalDoVenue($venue);
        } catch (NotaFlowsProvisionamentoException) {
            $this->marcarBloqueada($nota, 'vinculo_indisponivel');

            return;
        }

        $nota->forceFill([
            'tentativas_envio' => ((int) $nota->tentativas_envio) + 1,
            'enviada_em' => now(),
        ])->save();

        try {
            $resposta = $this->emissaoApi->emitirNfce($principal, $nota->chave_idempotencia, $payload);
        } catch (NotaFlowsAcessoNegadoException $e) {
            $this->marcarBloqueadaProvedor($nota, $e);

            return;
        } catch (NotaFlowsValidacaoException|NotaFlowsConflitoException $e) {
            $this->marcarRecusada($nota, $e);

            return;
        } catch (NotaFlowsLimiteException $e) {
            $this->voltarAguardando($nota);
            $this->logEmissao('reagendada', $nota, $e->codigo(), $e->status());

            if ($e->retryAfter() !== null) {
                throw new EmissaoReagendadaException($e->retryAfter());
            }

            throw $e;
        } catch (NotaFlowsServidorException|NotaFlowsConexaoException|NotaFlowsAutenticacaoException|NotaFlowsProtocoloException $e) {
            $this->voltarAguardando($nota);
            $this->logEmissao('reagendada', $nota, $e->codigo(), $e->status());

            throw $e;
        }

        $proximaSincronizacao = ($nota->enviada_em ?? now())
            ->copy()
            ->addSeconds((int) config('notaflows.sincronizacao.primeira_consulta', 120));

        $nota->forceFill([
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $resposta['referencia'],
            'ambiente' => $resposta['ambiente'],
            'status_provedor' => $resposta['status'],
            'motivo_codigo' => null,
            'motivo_detalhe' => null,
            'proxima_sincronizacao_em' => $proximaSincronizacao,
            'tentativas_sync' => 0,
            'sincronizacao_expirada_em' => null,
            'sincronizacao_erro_codigo' => null,
        ])->save();

        NotaFlowsOrganizacao::query()
            ->where('venue_id', $nota->venue_id)
            ->where(function ($query) use ($proximaSincronizacao): void {
                $query->whereNull('proxima_sincronizacao_em')
                    ->orWhere('proxima_sincronizacao_em', '>', $proximaSincronizacao);
            })
            ->update(['proxima_sincronizacao_em' => $proximaSincronizacao]);

        $this->logEmissao('enviada', $nota, null, null);
    }

    private function elegivel(FiscalNote $nota): bool
    {
        if ($nota->estado === FiscalNoteEstado::Aguardando) {
            return true;
        }

        return $nota->estado->podeReenviar($nota->motivo_codigo);
    }

    private function montarPayload(FiscalNote $nota): ?MontagemEmissao
    {
        try {
            $settings = VenueFiscalSettings::query()->where('venue_id', $nota->venue_id)->first();

            if ($settings === null) {
                throw new EmissaoNfceBloqueadaException('venue_fiscal_incompleto');
            }

            $attendance = Attendance::query()->whereKey($nota->attendance_id)->first();

            if ($attendance === null) {
                throw new EmissaoNfceBloqueadaException('comanda_nao_fechada');
            }

            return $this->montarEmissao->execute($attendance, $settings);
        } catch (EmissaoNfceBloqueadaException $e) {
            $this->marcarBloqueada($nota, $e->codigo(), $e->detalhe());

            return null;
        }
    }

    private function gravarSnapshots(FiscalNote $nota, MontagemEmissao $montagem): void
    {
        $ids = array_keys($montagem->snapshots);

        if ($ids === []) {
            return;
        }

        $itens = OrderItem::query()->whereIn('id', $ids)->get();

        foreach ($itens as $item) {
            $snapshot = $montagem->snapshots[(string) $item->getKey()] ?? null;

            if (! is_array($snapshot)) {
                continue;
            }

            if ($nota->tentativa > 1) {
                $item->gravarSnapshotFiscal($snapshot, true);
            } elseif (! $item->possuiSnapshotFiscal()) {
                $item->gravarSnapshotFiscal($snapshot);
            }
        }
    }

    private function marcarBloqueada(FiscalNote $nota, string $codigo, array $detalhe = []): void
    {
        $nota->forceFill([
            'estado' => FiscalNoteEstado::Bloqueada,
            'motivo_codigo' => $codigo,
            'motivo_detalhe' => $detalhe === [] ? null : $detalhe,
        ])->save();

        $this->logEmissao('bloqueada', $nota, $codigo, null);
    }

    private function marcarBloqueadaProvedor(FiscalNote $nota, NotaFlowsAcessoNegadoException $e): void
    {
        $codigo = is_string($e->codigo()) && in_array($e->codigo(), self::CODIGOS_403, true)
            ? $e->codigo()
            : 'acesso_negado';

        $erros = $this->sanitizarErros($e->erros());

        $nota->forceFill([
            'estado' => FiscalNoteEstado::BloqueadaProvedor,
            'motivo_codigo' => $codigo,
            'motivo_detalhe' => $erros === [] ? null : ['erros' => $erros],
        ])->save();

        $this->logEmissao('bloqueada_provedor', $nota, $codigo, 403);
    }

    private function marcarRecusada(FiscalNote $nota, NotaFlowsValidacaoException|NotaFlowsConflitoException $e): void
    {
        $codigo = $e->codigo();
        $codigo = is_string($codigo) && $codigo !== '' ? $codigo : 'validacao_falhou';
        $erros = $this->sanitizarErros($e->erros());

        $nota->forceFill([
            'estado' => FiscalNoteEstado::Recusada,
            'motivo_codigo' => $codigo,
            'motivo_detalhe' => $erros === [] ? null : ['erros' => $erros],
        ])->save();

        $this->logEmissao('recusada', $nota, $codigo, $e->status());
    }

    private function voltarAguardando(FiscalNote $nota): void
    {
        $nota->forceFill([
            'estado' => FiscalNoteEstado::Aguardando,
            'motivo_codigo' => null,
            'motivo_detalhe' => null,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $erros
     * @return list<array{campo: string, mensagem: string}>
     */
    private function sanitizarErros(array $erros): array
    {
        $lista = [];

        foreach ($erros as $campo => $valor) {
            if (count($lista) >= 10) {
                break;
            }

            $nomeCampo = is_string($campo) ? $campo : 'erro';

            if (is_string($valor)) {
                $lista[] = ['campo' => $nomeCampo, 'mensagem' => mb_substr($valor, 0, 200)];

                continue;
            }

            if (! is_array($valor)) {
                continue;
            }

            foreach ($valor as $item) {
                if (count($lista) >= 10) {
                    break;
                }

                if (is_string($item)) {
                    $lista[] = ['campo' => $nomeCampo, 'mensagem' => mb_substr($item, 0, 200)];
                } elseif (is_array($item) && is_string($item['mensagem'] ?? null)) {
                    $lista[] = [
                        'campo' => is_string($item['campo'] ?? null) ? $item['campo'] : $nomeCampo,
                        'mensagem' => mb_substr($item['mensagem'], 0, 200),
                    ];
                }
            }
        }

        return $lista;
    }

    private function venueCorrente(FiscalNote $nota): ?Venue
    {
        if (app()->bound('tenant')) {
            $tenant = app('tenant');

            if ($tenant instanceof Venue) {
                return $tenant;
            }
        }

        return Venue::query()->find($nota->venue_id);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function hashPayload(array $payload): string
    {
        $canonico = $this->ordenarChaves($payload);

        return hash('sha256', json_encode($canonico, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<mixed>  $valor
     * @return array<mixed>
     */
    private function ordenarChaves(array $valor): array
    {
        if (array_is_list($valor)) {
            return array_map(fn ($item) => is_array($item) ? $this->ordenarChaves($item) : $item, $valor);
        }

        ksort($valor);

        foreach ($valor as $chave => $item) {
            if (is_array($item)) {
                $valor[$chave] = $this->ordenarChaves($item);
            }
        }

        return $valor;
    }

    private function logEmissao(string $evento, FiscalNote $nota, ?string $codigo, ?int $statusHttp = null): void
    {
        Log::info('notaflows.emissao.'.$evento, [
            'venue_id' => (string) $nota->venue_id,
            'fiscal_note_id' => (string) $nota->getKey(),
            'estado' => $nota->estado?->value,
            'codigo' => $codigo,
            'status_http' => $statusHttp,
        ]);
    }
}
