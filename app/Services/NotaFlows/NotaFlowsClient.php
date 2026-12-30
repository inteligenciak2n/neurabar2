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

    public function baixar(
        NotaFlowsPrincipal $principal,
        string $caminho,
        array $tiposAceitos,
        int $maxBytes,
    ): NotaFlowsArquivo {
        NotaFlowsValidadorRequisicao::validar('GET', $caminho);

        $url = $this->montarUrl($caminho, []);
        $token = $this->tokenManager->token($principal);
        $hostOriginal = parse_url($url, PHP_URL_HOST);
        $origem = $hostOriginal !== null ? strtolower((string) $hostOriginal) : '';

        $tipos = array_values(array_map(
            static fn ($tipo): string => strtolower(trim((string) $tipo)),
            $tiposAceitos,
        ));

        $maxRedirects = max(0, (int) config('notaflows.documentos.max_redirects', 2));
        $renovou401 = false;
        $redirects = 0;

        while (true) {
            $cabecalhos = ['User-Agent' => NotaFlowsCabecalhos::userAgent()];

            $hostAtual = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));

            if ($hostAtual === $origem && $token !== null) {
                $cabecalhos['Authorization'] = 'Bearer '.$token;
            }

            if ($tipos !== []) {
                $cabecalhos['Accept'] = implode(', ', $tipos);
            }

            $inicio = microtime(true);

            try {
                $response = Http::timeout((int) config('notaflows.timeout_segundos', 30))
                    ->connectTimeout((int) config('notaflows.connect_timeout_segundos', 5))
                    ->withHeaders($cabecalhos)
                    ->withoutRedirecting()
                    ->get($url);
            } catch (ConnectionException) {
                $this->logTentativa('GET', $caminho, null, $this->duracaoMs($inicio), 1, 'conexao', $principal->rotulo());

                throw new NotaFlowsConexaoException(
                    'NotaFlows conexao: falha de conexão com a API.',
                    null,
                    'conexao',
                    'conexao',
                );
            }

            $status = $response->status();

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($redirects >= $maxRedirects) {
                    throw new NotaFlowsProtocoloException(
                        'NotaFlows documento_resposta_invalida: redirects excederam o limite.',
                        $status,
                        'documento_resposta_invalida',
                        'documento_resposta_invalida',
                    );
                }

                $location = $response->header('Location');
                $location = is_array($location) ? ($location[0] ?? '') : (string) $location;

                $proxima = $this->resolverRedirect($url, trim($location));

                if ($proxima === null) {
                    throw new NotaFlowsProtocoloException(
                        'NotaFlows documento_resposta_invalida: redirect inválido ou não https.',
                        $status,
                        'documento_resposta_invalida',
                        'documento_resposta_invalida',
                    );
                }

                $url = $proxima;
                $redirects++;

                continue;
            }

            if ($status >= 200 && $status < 300) {
                $contentTypeBruto = $response->header('Content-Type');
                $contentType = strtolower(trim(explode(';', (string) $contentTypeBruto)[0] ?? ''));

                if ($tipos !== [] && ! in_array($contentType, $tipos, true)) {
                    throw new NotaFlowsProtocoloException(
                        'NotaFlows documento_resposta_invalida: Content-Type inesperado.',
                        $status,
                        'documento_resposta_invalida',
                        'documento_resposta_invalida',
                    );
                }

                $corpo = $response->body();

                if (strlen($corpo) > $maxBytes) {
                    throw new NotaFlowsProtocoloException(
                        'NotaFlows documento_resposta_invalida: documento excede o limite de tamanho.',
                        $status,
                        'documento_resposta_invalida',
                        'documento_resposta_invalida',
                    );
                }

                $this->logTentativa('GET', $caminho, $status, $this->duracaoMs($inicio), 1, null, $principal->rotulo());

                return new NotaFlowsArquivo($corpo, $contentType);
            }

            $excecao = NotaFlowsProblema::deResposta($response);
            $this->logTentativa('GET', $caminho, $status, $this->duracaoMs($inicio), 1, $excecao->codigo(), $principal->rotulo());

            if ($status === 401 && ! $renovou401) {
                $renovou401 = true;
                $this->tokenManager->invalidar($principal);
                $token = $this->tokenManager->token($principal);

                continue;
            }

            throw $excecao;
        }
    }

    /**
     * Resolve o destino de um redirect; só aceita https absoluto/relativo no mesmo esquema.
     */
    private function resolverRedirect(string $urlAtual, string $location): ?string
    {
        if ($location === '' || str_contains($location, "\n") || str_contains($location, "\r")) {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            $esquema = strtolower((string) parse_url($location, PHP_URL_SCHEME));

            if ($esquema !== 'https' || parse_url($location, PHP_URL_HOST) === null) {
                return null;
            }

            return $location;
        }

        if (str_starts_with($location, '//')) {
            return null;
        }

        $partes = parse_url($urlAtual);

        if (! is_array($partes) || ($partes['scheme'] ?? '') !== 'https' || ! isset($partes['host'])) {
            return null;
        }

        $base = $partes['scheme'].'://'.$partes['host'];

        if (isset($partes['port'])) {
            $base .= ':'.$partes['port'];
        }

        if (str_starts_with($location, '/')) {
            return $base.$location;
        }

        $diretorio = rtrim(dirname((string) ($partes['path'] ?? '/')), '/');

        return $base.$diretorio.'/'.$location;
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
