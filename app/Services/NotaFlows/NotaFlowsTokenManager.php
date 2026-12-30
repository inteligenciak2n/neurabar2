<?php

namespace App\Services\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConexaoException;
use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Obtém e cacheia tokens OAuth2 client_credentials por principal.
 *
 * Único estado compartilhado é o cache (nenhum estado em memória da instância).
 * Chave por sha256(base_url|client_id); o secret nunca entra em chave, cache ou log.
 * Obtenção sob lock de single-flight, com releitura do cache após adquirir o lock.
 */
final class NotaFlowsTokenManager
{
    private readonly Closure $dormir;

    public function __construct(?Closure $dormir = null)
    {
        $this->dormir = $dormir ?? static function (int $milissegundos): void {
            usleep($milissegundos * 1000);
        };
    }

    public function token(NotaFlowsPrincipal $principal): string
    {
        $clientId = trim($principal->clientId());
        $clientSecret = $principal->clientSecret();
        $tokenUrl = $this->tokenUrl();

        if ($clientId === '' || $clientSecret === '' || $tokenUrl === '') {
            throw $this->naoConfigurado($clientId === '' || $clientSecret === '', $tokenUrl === '');
        }

        $store = Cache::store(config('notaflows.cache_store'));
        $chave = $principal->chaveCache();

        $token = $store->get($chave);
        if (is_string($token) && $token !== '') {
            return $token;
        }

        $lock = null;
        $adquiriuLock = false;

        try {
            $lock = $store->lock('notaflows:token-lock:'.$this->hashPrincipal($principal), 10);
            $adquiriuLock = (bool) $lock->block(5);
        } catch (LockTimeoutException) {
            $adquiriuLock = false;
            $lock = null;
        }

        if (! $adquiriuLock) {
            Log::warning('notaflows.token_lock_timeout', [
                'principal' => $principal->rotulo(),
            ]);
        }

        try {
            $token = $store->get($chave);
            if (is_string($token) && $token !== '') {
                return $token;
            }

            [$accessToken, $expiresIn] = $this->solicitarToken($tokenUrl, $principal);

            $margem = (int) config('notaflows.token_margem_segundos', 60);
            $ttl = min($expiresIn - $margem, 840);

            if ($ttl > 0) {
                $store->put($chave, $accessToken, $ttl);
            }

            return $accessToken;
        } finally {
            if ($adquiriuLock && $lock !== null) {
                $lock->release();
            }
        }
    }

    public function invalidar(NotaFlowsPrincipal $principal): void
    {
        Cache::store(config('notaflows.cache_store'))->forget($principal->chaveCache());
    }

    private function tokenUrl(): string
    {
        $tokenUrl = trim((string) config('notaflows.token_url'));

        if ($tokenUrl !== '') {
            return $tokenUrl;
        }

        $baseUrl = rtrim(trim((string) config('notaflows.base_url')), '/');

        return $baseUrl === '' ? '' : $baseUrl.'/oauth/token';
    }

    private function hashPrincipal(NotaFlowsPrincipal $principal): string
    {
        $baseUrl = rtrim((string) config('notaflows.base_url'), '/');

        return hash('sha256', $baseUrl.'|'.$principal->clientId());
    }

    private function naoConfigurado(bool $credencialVazia, bool $urlVazia): NotaFlowsConfiguracaoException
    {
        $faltando = [];

        if ($credencialVazia) {
            $faltando[] = 'NOTA_FLOWS_CLIENT_ID_REVENDEDOR/NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR (ou credencial delegada não vazia)';
        }

        if ($urlVazia) {
            $faltando[] = 'NOTA_FLOWS_BASE_URL/NOTA_FLOWS_TOKEN_URL';
        }

        return new NotaFlowsConfiguracaoException(
            'NotaFlows nao_configurado: '.implode(' e ', $faltando).' ausente(s).',
            null,
            'nao_configurado',
            'nao_configurado',
        );
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function solicitarToken(string $tokenUrl, NotaFlowsPrincipal $principal): array
    {
        $maxTentativas = max(1, (int) config('notaflows.retry_tentativas', 3));
        $transientes = 0;
        $clientId = trim($principal->clientId());
        $clientSecret = $principal->clientSecret();

        $dadosToken = [
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ];

        $escopo = $this->escopoDoPrincipal($principal);

        if ($escopo !== null) {
            $dadosToken['scope'] = $escopo;
        }

        while (true) {
            try {
                $response = Http::asForm()
                    ->acceptJson()
                    ->timeout((int) config('notaflows.timeout_segundos', 30))
                    ->connectTimeout((int) config('notaflows.connect_timeout_segundos', 5))
                    ->withHeaders(['User-Agent' => NotaFlowsCabecalhos::userAgent()])
                    ->post($tokenUrl, $dadosToken);
            } catch (ConnectionException) {
                $excecao = new NotaFlowsConexaoException(
                    'NotaFlows conexao: falha de conexão com o endpoint de token.',
                    null,
                    'conexao',
                    'conexao',
                );

                if ($transientes < $maxTentativas - 1) {
                    $transientes++;
                    ($this->dormir)($this->backoffMs($transientes));

                    continue;
                }

                throw $excecao;
            }

            $status = $response->status();

            if ($status >= 200 && $status < 300) {
                return $this->interpretarToken($response);
            }

            $error = $response->json('error');

            if ($status === 401 || ($status === 400 && in_array($error, ['invalid_client', 'invalid_scope', 'unauthorized_client'], true))) {
                $codigo = is_string($error) && $error !== '' ? $error : 'nao_autenticado';
                $descricao = $response->json('error_description');
                $titulo = is_string($descricao) && $descricao !== '' ? $descricao : $codigo;

                throw new NotaFlowsAutenticacaoException(
                    sprintf('NotaFlows %d %s: %s', $status, $codigo, $titulo),
                    $status,
                    $codigo,
                    $titulo,
                );
            }

            $excecao = NotaFlowsProblema::deResposta($response);

            if ($excecao->ehTransitoria() && $transientes < $maxTentativas - 1) {
                $transientes++;
                ($this->dormir)($this->esperaMs($excecao->retryAfter(), $transientes));

                continue;
            }

            throw $excecao;
        }
    }

    private function escopoDoPrincipal(NotaFlowsPrincipal $principal): ?string
    {
        if ($principal->tipo() === NotaFlowsPrincipalTipo::Delegado) {
            $escopos = $principal->escopos();

            if ($escopos === null || $escopos === []) {
                return null;
            }

            $limpos = array_values(array_filter(
                array_map(static fn ($escopo): string => trim((string) $escopo), $escopos),
                static fn (string $escopo): bool => $escopo !== '',
            ));

            return $limpos === [] ? null : implode(' ', $limpos);
        }

        $oauthScope = config('notaflows.oauth_scope');

        return is_string($oauthScope) && trim($oauthScope) !== '' ? $oauthScope : null;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function interpretarToken(Response $response): array
    {
        $json = json_decode((string) $response->body(), true);

        if (! is_array($json)) {
            throw $this->respostaInvalida();
        }

        $accessToken = $json['access_token'] ?? null;
        $expiresIn = $json['expires_in'] ?? null;

        if (! is_string($accessToken) || trim($accessToken) === '') {
            throw $this->respostaInvalida();
        }

        if (! is_int($expiresIn) || $expiresIn <= 0) {
            throw $this->respostaInvalida();
        }

        return [$accessToken, $expiresIn];
    }

    private function respostaInvalida(): NotaFlowsProtocoloException
    {
        return new NotaFlowsProtocoloException(
            'NotaFlows resposta_invalida: resposta do endpoint de token inválida.',
            null,
            'resposta_invalida',
            'resposta_invalida',
        );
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
