<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsWebhookEstado;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsWebhooksApi;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Registro/recriação do webhook do vínculo no provedor (T6.3, D1, D3, D4).
 *
 * O segredo devolvido no 201 é gravado junto com `Ativo` num único update e
 * nunca entra em log, audit ou exceção.
 */
final class RegistrarWebhookNotaFlowsAction
{
    /**
     * @var list<NotaFlowsWebhookEstado>
     */
    private const ESTADOS_REGISTRAVEIS = [
        NotaFlowsWebhookEstado::Ausente,
        NotaFlowsWebhookEstado::Recriar,
        NotaFlowsWebhookEstado::Falhou,
        NotaFlowsWebhookEstado::BloqueadoAllowlist,
    ];

    public function __construct(
        private readonly NotaFlowsWebhooksApi $api,
        private readonly NotaFlowsCredencialResolver $resolver,
    ) {}

    public function execute(NotaFlowsOrganizacao $vinculo): NotaFlowsOrganizacao
    {
        $lock = Cache::lock('notaflows:webhook:'.$vinculo->id, 60);
        $adquiriu = false;

        try {
            try {
                $adquiriu = (bool) $lock->block(5);
            } catch (LockTimeoutException) {
                $adquiriu = false;
            }

            if (! $adquiriu) {
                return $vinculo;
            }

            $atual = NotaFlowsOrganizacao::query()->find($vinculo->id);

            if ($atual === null) {
                return $vinculo;
            }

            $vinculo = $atual;

            if (! $vinculo->estado->operavel()) {
                return $vinculo;
            }

            $estado = $vinculo->webhook_estado ?? NotaFlowsWebhookEstado::Ausente;

            if (! in_array($estado, self::ESTADOS_REGISTRAVEIS, true)) {
                return $vinculo;
            }

            $baseUrl = $this->baseUrl();

            if ($baseUrl === null) {
                return $this->marcarEstado($vinculo, NotaFlowsWebhookEstado::Falhou, 'webhook_base_url_ausente');
            }

            $venue = Venue::query()->find($vinculo->venue_id);

            if ($venue === null) {
                return $this->marcarEstado($vinculo, NotaFlowsWebhookEstado::Falhou, 'vinculo_em_estado_invalido');
            }

            try {
                $principal = $this->resolver->principalDoVenue($venue);
            } catch (NotaFlowsProvisionamentoException $e) {
                return $this->marcarEstado($vinculo, NotaFlowsWebhookEstado::Falhou, $e->codigo());
            }

            if ($estado === NotaFlowsWebhookEstado::Recriar
                && is_string($vinculo->webhook_referencia)
                && Str::isUuid($vinculo->webhook_referencia)) {
                $this->desativarBestEffort($principal, $vinculo->webhook_referencia);
            }

            $url = $baseUrl.'/api/notaflows/webhooks/vinculos/'.$vinculo->id;
            $tentativasCriacao = 0;

            while (true) {
                $tentativasCriacao++;

                try {
                    $resultado = $this->api->criar(
                        $principal,
                        'neurabar:webhook:'.$vinculo->id.':'.$vinculo->webhook_tentativa,
                        $url,
                        $this->eventos(),
                    );
                } catch (NotaFlowsValidacaoException $e) {
                    if ($e->codigo() === 'webhook_dominio_nao_permitido') {
                        return $this->marcarEstado(
                            $vinculo,
                            NotaFlowsWebhookEstado::BloqueadoAllowlist,
                            $e->codigo(),
                        );
                    }

                    return $this->marcarEstado($vinculo, NotaFlowsWebhookEstado::Falhou, $e->codigo() ?? 'validacao_falhou');
                } catch (NotaFlowsConflitoException $e) {
                    if ($e->codigo() === 'webhook_ja_existe' && $tentativasCriacao === 1) {
                        $this->desativarWebhookDeMesmaUrl($principal, $url);
                        $this->incrementarTentativa($vinculo);

                        continue;
                    }

                    if ($e->ehTransitoria()) {
                        throw $e;
                    }

                    return $this->marcarEstado($vinculo, NotaFlowsWebhookEstado::Falhou, $e->codigo() ?? 'conflito');
                } catch (NotaFlowsAcessoNegadoException $e) {
                    return $this->marcarEstado($vinculo, NotaFlowsWebhookEstado::Falhou, $e->codigo() ?? 'acesso_negado');
                } catch (NotaFlowsException $e) {
                    if ($e->ehTransitoria()) {
                        throw $e;
                    }

                    return $this->marcarEstado(
                        $vinculo,
                        NotaFlowsWebhookEstado::Falhou,
                        $e->codigo() ?? 'erro_desconhecido',
                    );
                }

                if ($resultado['replay'] && ! $this->temSegredoLocal($vinculo)) {
                    if ($tentativasCriacao === 1) {
                        $vinculo->forceFill([
                            'webhook_referencia' => $resultado['referencia'],
                            'webhook_estado' => NotaFlowsWebhookEstado::Recriar,
                            'webhook_tentativa' => ((int) $vinculo->webhook_tentativa) + 1,
                            'webhook_ultimo_erro_codigo' => 'webhook_segredo_ausente',
                        ])->save();
                        $vinculo->refresh();

                        $this->desativarBestEffort($principal, $resultado['referencia']);

                        continue;
                    }

                    return $this->marcarEstado(
                        $vinculo,
                        NotaFlowsWebhookEstado::Falhou,
                        'webhook_segredo_ausente',
                    );
                }

                $dados = [
                    'webhook_referencia' => $resultado['referencia'],
                    'webhook_estado' => NotaFlowsWebhookEstado::Ativo,
                    'webhook_registrado_em' => $vinculo->webhook_registrado_em ?? now(),
                    'webhook_ultimo_erro_codigo' => null,
                ];

                if (! $resultado['replay']
                    && is_string($resultado['segredo'])
                    && $resultado['segredo'] !== '') {
                    $dados['webhook_segredo'] = $resultado['segredo'];
                }

                $vinculo->forceFill($dados)->save();
                $vinculo->refresh();

                AuditLogger::record('notaflows.webhook_registrado', $vinculo, null, [
                    'webhook_referencia' => $vinculo->webhook_referencia,
                    'webhook_tentativa' => (int) $vinculo->webhook_tentativa,
                    'webhook_estado' => $vinculo->webhook_estado?->value,
                ]);

                return $vinculo;
            }
        } finally {
            if ($adquiriu) {
                $lock->release();
            }
        }
    }

    private function baseUrl(): ?string
    {
        $valor = config('notaflows.webhook.base_url');

        if (! is_string($valor) || trim($valor) === '') {
            return null;
        }

        $valor = rtrim(trim($valor), '/');
        $partes = parse_url($valor);

        if (! is_array($partes)
            || strtolower((string) ($partes['scheme'] ?? '')) !== 'https'
            || ! isset($partes['host'])
            || $partes['host'] === ''
            || isset($partes['query'])
            || isset($partes['fragment'])) {
            return null;
        }

        if (isset($partes['path']) && $partes['path'] !== '' && $partes['path'] !== '/') {
            return null;
        }

        return $valor;
    }

    /**
     * @return list<string>
     */
    private function eventos(): array
    {
        $eventos = config('notaflows.webhook.eventos', []);

        if (! is_array($eventos)) {
            return [];
        }

        return array_values(array_map(static fn ($evento): string => (string) $evento, $eventos));
    }

    private function temSegredoLocal(NotaFlowsOrganizacao $vinculo): bool
    {
        $segredo = $vinculo->webhook_segredo;

        return is_string($segredo) && $segredo !== '';
    }

    private function desativarBestEffort(NotaFlowsPrincipal $principal, string $referencia): void
    {
        try {
            $this->api->desativar($principal, $referencia);
        } catch (NotaFlowsException) {
            // best-effort: a criação com nova chave é o caminho oficial.
        }
    }

    private function desativarWebhookDeMesmaUrl(NotaFlowsPrincipal $principal, string $url): void
    {
        try {
            foreach ($this->api->listar($principal) as $webhook) {
                if ($webhook['url'] === $url && Str::isUuid($webhook['referencia'])) {
                    $this->desativarBestEffort($principal, $webhook['referencia']);
                }
            }
        } catch (NotaFlowsException) {
            // A nova tentativa com chave nova ainda pode resolver.
        }
    }

    private function incrementarTentativa(NotaFlowsOrganizacao $vinculo): void
    {
        $vinculo->forceFill([
            'webhook_tentativa' => ((int) $vinculo->webhook_tentativa) + 1,
        ])->save();
        $vinculo->refresh();
    }

    private function marcarEstado(
        NotaFlowsOrganizacao $vinculo,
        NotaFlowsWebhookEstado $estado,
        ?string $codigo,
    ): NotaFlowsOrganizacao {
        $vinculo->forceFill([
            'webhook_estado' => $estado,
            'webhook_ultimo_erro_codigo' => $codigo !== null ? mb_substr($codigo, 0, 64) : null,
        ])->save();
        $vinculo->refresh();

        return $vinculo;
    }
}
