<?php

namespace App\Services\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConexaoException;
use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Driver real do contrato NotaFlows.
 *
 * Sem estado em memória entre chamadas: token vem do NotaFlowsTokenManager
 * (cache), e cada requisição é validada localmente antes de qualquer I/O.
 * Retry é controlado por loop próprio (nunca ->retry() genérico): GET/HEAD ou
 * qualquer método com Idempotency-Key; POST/PUT/PATCH/DELETE sem chave nunca
 * são repetidos. 401 renova o token e repete uma única vez.
 */
final class NotaFlowsClient implements NotaFlowsContract
{
    private readonly Closure $dormir;

    public function __construct(
        private readonly NotaFlowsTokenManager $tokenManager,
        ?Closure $dormir = null,
    ) {
        $this->dormir = $dormir ?? static function (int $milissegundos): void {
            usleep($milissegundos * 1000);
        };
    }

    public function status(): array
    {
        return $this->requisitar(null, 'GET', '/v1/status')->json();
    }

    public function listarOrganizacoesDoRevendedor(): array
    {
        return $this->enviar(
            NotaFlowsPrincipal::revendedor(),
            'GET',
            '/v1/revendedor/organizacoes',
        )->json();
    }

    public function enviar(
        NotaFlowsPrincipal $principal,
        string $metodo,
        string $caminho,
        array $corpo = [],
        ?string $chaveIdempotencia = null,
        array $consulta = [],
        array $multipart = [],
    ): NotaFlowsResposta {
        NotaFlowsValidadorRequisicao::validar($metodo, $caminho, $corpo, $chaveIdempotencia, $multipart);

        return $this->requisitar(
            $principal,
            $metodo,
            $caminho,
            $corpo,
            $chaveIdempotencia,
            $consulta,
            $multipart,
        );
    }

    /**
     * @param  array<string, mixed>  $corpo
     * @param  array<string, mixed>  $consulta
     * @param  array<int, array<string, mixed>>  $multipart
     */
    private function requisitar(
        ?NotaFlowsPrincipal $principal,
        string $metodo,
        string $caminho,
        array $corpo = [],
        ?string $chaveIdempotencia = null,
        array $consulta = [],
        array $multipart = [],
    ): NotaFlowsResposta {
        $metodo = strtoupper($metodo);
        $url = $this->montarUrl($caminho, $consulta);

        $comToken = $principal !== null;
        $token = $comToken ? $this->tokenManager->token($principal) : null;

        $permiteRepeticao = in_array($metodo, ['GET', 'HEAD'], true) || $chaveIdempotencia !== null;
        $maxTentativas = max(1, (int) config('notaflows.retry_tentativas', 3));
        $transientes = 0;
        $renovou401 = false;
        $tentativa = 0;
        $rotulo = $principal?->rotulo() ?? 'publico';

        while (true) {
            $tentativa++;
            $inicio = microtime(true);
            $cabecalhos = ['User-Agent' => NotaFlowsCabecalhos::userAgent()];

            if ($token !== null) {
                $cabecalhos['Authorization'] = 'Bearer '.$token;
            }

            if ($chaveIdempotencia !== null) {
                $cabecalhos['Idempotency-Key'] = $chaveIdempotencia;
            }

            try {
                $response = $this->enviarHttp($metodo, $url, $corpo, $multipart, $cabecalhos);
            } catch (ConnectionException) {
                $duracao = $this->duracaoMs($inicio);
                $this->logTentativa($metodo, $caminho, null, $duracao, $tentativa, 'conexao', $rotulo);

                $excecao = new NotaFlowsConexaoException(
                    'NotaFlows conexao: falha de conexão com a API.',
                    null,
                    'conexao',
                    'conexao',
                );

                if ($permiteRepeticao && $transientes < $maxTentativas - 1) {
                    $transientes++;
                    $this->dormirMs($this->backoffMs($transientes));

                    continue;
                }

                throw $excecao;
            }

            $status = $response->status();
            $duracao = $this->duracaoMs($inicio);

            if ($status >= 200 && $status < 300) {
                try {
                    $json = $this->decodificarResposta($response);
                } catch (NotaFlowsProtocoloException $e) {
                    $this->logTentativa($metodo, $caminho, $status, $duracao, $tentativa, $e->codigo(), $rotulo);

                    throw $e;
                }

                $this->logTentativa($metodo, $caminho, $status, $duracao, $tentativa, null, $rotulo);

                return new NotaFlowsResposta($status, $json, $response->headers());
            }

            $excecao = NotaFlowsProblema::deResposta($response);
            $this->logTentativa($metodo, $caminho, $status, $duracao, $tentativa, $excecao->codigo(), $rotulo);

            if ($status === 401 && $comToken && ! $renovou401) {
                $renovou401 = true;
                $this->tokenManager->invalidar($principal);
                $token = $this->tokenManager->token($principal);

                continue;
            }

            if ($permiteRepeticao && $excecao->ehTransitoria() && $transientes < $maxTentativas - 1) {
                $transientes++;
                $this->dormirMs($this->esperaMs($excecao->retryAfter(), $transientes));

                continue;
            }

            throw $excecao;
        }
    }

    /**
     * @param  array<string, mixed>  $consulta
     */
    private function montarUrl(string $caminho, array $consulta): string
    {
        $baseUrl = rtrim(trim((string) config('notaflows.base_url')), '/');

        if ($baseUrl === '') {
            throw new NotaFlowsConfiguracaoException(
                'NotaFlows nao_configurado: NOTA_FLOWS_BASE_URL ausente.',
                null,
                'nao_configurado',
                'nao_configurado',
            );
        }

        $prefixo = trim((string) config('notaflows.api_prefix', '/api'), '/');
        $url = $baseUrl.($prefixo === '' ? '' : '/'.$prefixo).$caminho;

        if ($consulta !== []) {
            $url .= '?'.http_build_query($consulta, '', '&', PHP_QUERY_RFC3986);
        }

        return $url;
    }

    /**
     * @param  array<string, mixed>  $corpo
     * @param  array<int, array<string, mixed>>  $multipart
     * @param  array<string, string>  $cabecalhos
     */
    private function enviarHttp(
        string $metodo,
        string $url,
        array $corpo,
        array $multipart,
        array $cabecalhos,
    ): Response {
        $request = Http::acceptJson()
            ->timeout((int) config('notaflows.timeout_segundos', 30))
            ->connectTimeout((int) config('notaflows.connect_timeout_segundos', 5))
            ->withHeaders($cabecalhos);

        if ($multipart !== []) {
            return $request->asMultipart()->send($metodo, $url, ['multipart' => $multipart]);
        }

        if ($corpo !== []) {
            return $request->send($metodo, $url, ['json' => $corpo]);
        }

        return $request->send($metodo, $url);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodificarResposta(Response $response): array
    {
        $corpo = trim((string) $response->body());

        if ($corpo === '') {
            return [];
        }

        $decodificado = json_decode($corpo, true);

        if (! is_array($decodificado)) {
            throw new NotaFlowsProtocoloException(
                'NotaFlows resposta_invalida: resposta 2xx sem JSON válido.',
                $response->status(),
                'resposta_invalida',
                'resposta_invalida',
            );
        }

        return $decodificado;
    }

    private function logTentativa(
        string $metodo,
        string $caminho,
        ?int $status,
        int $duracaoMs,
        int $tentativa,
        ?string $codigo,
        string $principal,
    ): void {
        $contexto = [
            'metodo' => $metodo,
            'caminho' => $caminho,
            'status' => $status,
            'duracao_ms' => $duracaoMs,
            'tentativa' => $tentativa,
            'principal' => $principal,
        ];

        if ($codigo !== null) {
            $contexto['codigo'] = $codigo;
        }

        Log::info('notaflows.request', $contexto);
    }

    private function duracaoMs(float $inicio): int
    {
        return (int) round((microtime(true) - $inicio) * 1000);
    }

    private function dormirMs(int $milissegundos): void
    {
        if ($milissegundos > 0) {
            ($this->dormir)($milissegundos);
        }
    }

    private function backoffMs(int $tentativaTransiente): int
    {
        $base = max(0, (int) config('notaflows.retry_base_ms', 200));
        $max = max($base, (int) config('notaflows.retry_max_ms', 5000));
        $atraso = min($base * (2 ** max(0, $tentativaTransiente - 1)), $max);
        $jitter = $atraso > 0 ? random_int(0, min(100, $atraso)) : 0;

        return (int) min($atraso + $jitter, $max);
    }

    private function esperaMs(?int $retryAfterSegundos, int $tentativaTransiente): int
    {
        if ($retryAfterSegundos !== null) {
            return max(0, min($retryAfterSegundos, 5) * 1000);
        }

        return $this->backoffMs($tentativaTransiente);
    }
}
