<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsWebhookEventoStatus;
use App\Jobs\NotaFlows\ProcessarWebhookNotaFlowsJob;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\NotaFlowsWebhookEvento;
use App\Support\NotaFlows\AssinaturaWebhook;
use App\Support\NotaFlows\ExtratorEventoWebhook;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recebe uma entrega pública de webhook: valida HMAC por linha, deduplica e
 * enfileira o processamento (T6.4, D1, D5, D12, D13).
 *
 * Ordem obrigatória: HMAC antes de qualquer parse do corpo. O corpo cru, o
 * cabeçalho e o segredo nunca vão para log ou resposta; 401 é uniforme.
 */
final class ReceberWebhookNotaFlowsAction
{
    public const ORIGEM_VINCULO = 'vinculo';

    public const ORIGEM_TRANSFERENCIA = 'transferencia';

    /**
     * @var list<string>
     */
    private const EVENTOS_TRANSFERENCIA = [
        'transferencia.concluida',
        'transferencia.recusada',
    ];

    /**
     * @return array{http: int, corpo: array<string, mixed>}
     */
    public function execute(
        string $origemTipo,
        string $origemId,
        string $corpoCru,
        ?string $cabecalhoAssinatura,
        int $agora,
    ): array {
        if (! Str::isUuid($origemId) || ! in_array($origemTipo, [self::ORIGEM_VINCULO, self::ORIGEM_TRANSFERENCIA], true)) {
            return $this->resposta(401, ['codigo' => 'assinatura_invalida']);
        }

        $linha = $origemTipo === self::ORIGEM_VINCULO
            ? NotaFlowsOrganizacao::query()->find($origemId)
            : NotaFlowsTransferencia::query()->find($origemId);

        $segredo = $linha?->webhook_segredo;

        if (! is_string($segredo) || $segredo === '') {
            return $this->resposta(401, ['codigo' => 'assinatura_invalida']);
        }

        $tolerancia = (int) config('notaflows.webhook.tolerancia_segundos', 300);

        $valida = AssinaturaWebhook::verificar(
            (string) $cabecalhoAssinatura,
            $corpoCru,
            $segredo,
            $agora,
            $tolerancia,
        );

        if (! $valida) {
            Log::warning('notaflows.webhook.assinatura_invalida', [
                'origem_tipo' => $origemTipo,
                'origem_id' => $origemId,
            ]);

            return $this->resposta(401, ['codigo' => 'assinatura_invalida']);
        }

        $objeto = json_decode($corpoCru);
        $erroJson = json_last_error();

        if ($erroJson !== JSON_ERROR_NONE || ! ($objeto instanceof \stdClass)) {
            return $this->resposta(400, ['codigo' => 'corpo_invalido']);
        }

        $corpo = json_decode($corpoCru, true);

        if (! is_array($corpo)) {
            return $this->resposta(400, ['codigo' => 'corpo_invalido']);
        }

        $extraido = ExtratorEventoWebhook::extrair($corpo);
        $evento = $extraido['evento'];
        $referencia = $extraido['referencia'];

        $dedupHash = hash('sha256', implode('|', [
            $origemTipo,
            $origemId,
            $evento ?? '',
            $referencia ?? '',
        ]));

        [$status, $erroCodigo] = $this->classificar($origemTipo, $evento, $referencia);

        $registro = new NotaFlowsWebhookEvento;
        $registro->forceFill([
            'origem_tipo' => $origemTipo,
            'origem_id' => $origemId,
            'evento' => $evento,
            'referencia' => $referencia,
            'dedup_hash' => $dedupHash,
            'status' => $status,
            'erro_codigo' => $erroCodigo,
            'dados_minimos' => $extraido['valido_ate'] !== null ? ['valido_ate' => $extraido['valido_ate']] : null,
            'tentativas' => 0,
            'recebido_em' => now(),
        ]);

        try {
            DB::connection('saas')->transaction(static function () use ($registro): void {
                $registro->save();
            });
        } catch (UniqueConstraintViolationException) {
            return $this->resposta(200, ['recebido' => true, 'duplicado' => true]);
        } catch (QueryException) {
            return $this->resposta(503, ['codigo' => 'indisponivel']);
        } catch (Throwable) {
            return $this->resposta(503, ['codigo' => 'indisponivel']);
        }

        if ($status !== NotaFlowsWebhookEventoStatus::Recebido) {
            return $this->resposta(202, ['recebido' => true]);
        }

        if ($origemTipo === self::ORIGEM_VINCULO) {
            try {
                NotaFlowsOrganizacao::query()
                    ->whereKey($origemId)
                    ->update(['webhook_ultima_entrega_em' => now()]);
            } catch (Throwable) {
                // A entrega já está durável; o job e o varredor cuidam do resto.
            }
        }

        try {
            ProcessarWebhookNotaFlowsJob::dispatch((string) $registro->id);
        } catch (Throwable $e) {
            Log::warning('notaflows.webhook.dispatch_falhou', [
                'evento_id' => (string) $registro->id,
                'erro' => $e::class,
            ]);
        }

        return $this->resposta(202, ['recebido' => true]);
    }

    /**
     * @return array{0: NotaFlowsWebhookEventoStatus, 1: ?string}
     */
    private function classificar(string $origemTipo, ?string $evento, ?string $referencia): array
    {
        $eventosVinculo = config('notaflows.webhook.eventos', []);

        if (! is_array($eventosVinculo)) {
            $eventosVinculo = [];
        }

        $eventosVinculo = array_values(array_map(static fn ($item): string => (string) $item, $eventosVinculo));

        if ($origemTipo === self::ORIGEM_TRANSFERENCIA) {
            if (in_array($evento, self::EVENTOS_TRANSFERENCIA, true)) {
                return [NotaFlowsWebhookEventoStatus::Recebido, null];
            }

            if ($evento !== null && in_array($evento, $eventosVinculo, true)) {
                return [NotaFlowsWebhookEventoStatus::Ignorado, 'evento_de_outra_origem'];
            }

            return [NotaFlowsWebhookEventoStatus::Ignorado, 'evento_nao_assinado'];
        }

        if (in_array($evento, self::EVENTOS_TRANSFERENCIA, true)) {
            return [NotaFlowsWebhookEventoStatus::Ignorado, 'evento_de_outra_origem'];
        }

        if ($evento === null || ! in_array($evento, $eventosVinculo, true)) {
            return [NotaFlowsWebhookEventoStatus::Ignorado, 'evento_nao_assinado'];
        }

        if ($evento !== 'certificado.vencendo' && $referencia === null) {
            return [NotaFlowsWebhookEventoStatus::Ignorado, 'corpo_sem_referencia'];
        }

        return [NotaFlowsWebhookEventoStatus::Recebido, null];
    }

    /**
     * @param  array<string, mixed>  $corpo
     * @return array{http: int, corpo: array<string, mixed>}
     */
    private function resposta(int $http, array $corpo): array
    {
        return ['http' => $http, 'corpo' => $corpo];
    }
}
