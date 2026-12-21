<?php

namespace App\Actions\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsConfiguracaoFiscalApi;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Cadastro idempotente e confirmável do emitente (+ série NFC-e) (T3.4).
 *
 * A referência local só é gravada depois de confirmação (201/200, replay ou
 * 409 confirmado por leitura); nunca envia `ambiente`.
 */
final class CadastrarEmitenteNotaFlowsAction
{
    public function __construct(
        private readonly NotaFlowsConfiguracaoFiscalApi $api,
        private readonly NotaFlowsCredencialResolver $resolver,
    ) {}

    /**
     * @return array{referencia: string, ja_configurado: bool, serie_reparada: bool}
     */
    public function execute(Venue $venue): array
    {
        $lock = Cache::lock('notaflows:fiscal:'.$venue->id, 120);
        $adquiriu = false;

        try {
            try {
                $adquiriu = (bool) $lock->block(5);
            } catch (LockTimeoutException) {
                $adquiriu = false;
            }

            if (! $adquiriu) {
                throw new NotaFlowsProvisionamentoException(
                    'Configuração fiscal já está em andamento.',
                    'fiscal_em_andamento',
                );
            }

            $principal = $this->resolver->principalDoVenue($venue);

            $settings = $this->carregarSettingsValidos($venue);
            $cnpj = $this->cnpjDoVenue($venue);
            $corpo = $this->montarCorpo($settings, $cnpj);
            $chave = $this->chaveEmitente($venue, $corpo);

            $jaConfigurado = false;
            $serieAtual = (int) ($settings->serie_nfce ?? 1);
            $ultimoNumero = (int) ($settings->ultimo_numero_nfce ?? 0);

            $referenciaLocal = $settings->emitente_referencia;

            if (is_string($referenciaLocal) && Str::isUuid($referenciaLocal)) {
                try {
                    $emitentes = $this->api->listarEmitentes($principal);
                } catch (NotaFlowsException $e) {
                    throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
                }

                $emitente = $this->emitenteConfirmado($emitentes, $referenciaLocal, $cnpj);

                if ($emitente === null) {
                    throw NotaFlowsConfiguracaoFiscalException::porCodigo('emitente_inconsistente', 409);
                }

                $referencia = $referenciaLocal;
                $jaConfigurado = true;
                $seriesAtuais = is_array($emitente['series'] ?? null) ? $emitente['series'] : [];
            } else {
                try {
                    $resposta = $this->api->criarEmitente($principal, $chave, $corpo);
                    $referencia = $resposta['referencia'];
                    $seriesAtuais = $resposta['series'];
                } catch (NotaFlowsConflitoException $e) {
                    if ($e->codigo() !== 'emitente_ja_cadastrado') {
                        throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
                    }

                    try {
                        $emitentes = $this->api->listarEmitentes($principal);
                    } catch (NotaFlowsException $e2) {
                        throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e2);
                    }

                    $emitente = $this->emitentePorCnpj($emitentes, $cnpj);
                    $referencia = is_array($emitente) ? ($emitente['referencia'] ?? null) : null;

                    if ($emitente === null || ! is_string($referencia) || ! Str::isUuid($referencia)) {
                        throw NotaFlowsConfiguracaoFiscalException::porCodigo('emitente_inconsistente', 409);
                    }

                    $jaConfigurado = true;
                    $seriesAtuais = is_array($emitente['series'] ?? null) ? $emitente['series'] : [];
                } catch (NotaFlowsException $e) {
                    throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
                }
            }

            $serieReparada = false;

            if ($this->serieNfceAtiva($seriesAtuais) === null) {
                $serieReparada = true;
                $this->repararSerie($principal, $venue, $referencia, $serieAtual, $ultimoNumero);
            }

            $settings->forceFill([
                'emitente_referencia' => $referencia,
                'emitente_cadastrado_em' => now(),
            ])->save();

            AuditLogger::record('notaflows.fiscal.emitente_cadastrado', $settings, null, [
                'emitente_referencia' => $referencia,
                'ja_configurado' => $jaConfigurado,
            ]);

            Log::info('notaflows.fiscal.emitente_cadastrado', [
                'venue_id' => $venue->id,
                'etapa' => 'emitente',
                'codigo' => 'ok',
                'ja_configurado' => $jaConfigurado,
            ]);

            return [
                'referencia' => $referencia,
                'ja_configurado' => $jaConfigurado,
                'serie_reparada' => $serieReparada,
            ];
        } catch (NotaFlowsProvisionamentoException $e) {
            Log::warning('notaflows.fiscal.emitente_falhou', [
                'venue_id' => $venue->id,
                'etapa' => 'emitente',
                'codigo' => $e->codigo(),
                'ja_configurado' => false,
            ]);

            throw $e;
        } catch (NotaFlowsException $e) {
            Log::warning('notaflows.fiscal.emitente_falhou', [
                'venue_id' => $venue->id,
                'etapa' => 'emitente',
                'codigo' => $e->codigo() ?? 'erro_desconhecido',
                'ja_configurado' => false,
            ]);

            throw $e;
        } finally {
            if ($adquiriu) {
                $lock->release();
            }
        }
    }

    private function carregarSettingsValidos(Venue $venue): VenueFiscalSettings
    {
        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();

        if ($settings === null) {
            throw NotaFlowsConfiguracaoFiscalException::porCodigo('fiscal_incompleto', 422);
        }

        $obrigatorios = [
            'razao_social',
            'inscricao_estadual',
            'crt',
            'uf',
            'codigo_municipio',
            'municipio',
            'logradouro',
            'numero',
            'bairro',
            'cep',
        ];

        foreach ($obrigatorios as $campo) {
            if ($this->vazio($settings->getAttribute($campo))) {
                throw NotaFlowsConfiguracaoFiscalException::porCodigo('fiscal_incompleto', 422);
            }
        }

        $crt = (int) $settings->crt;

        if (! in_array($crt, [1, 3], true)) {
            throw NotaFlowsConfiguracaoFiscalException::porCodigo('fiscal_incompleto', 422);
        }

        if ($crt === 3 && ! in_array($settings->regime_pis_cofins, ['cumulativo', 'nao_cumulativo'], true)) {
            throw NotaFlowsConfiguracaoFiscalException::porCodigo('fiscal_incompleto', 422);
        }

        $serie = (int) ($settings->serie_nfce ?? 1);
        $ultimo = (int) ($settings->ultimo_numero_nfce ?? 0);

        if ($serie < 0 || $serie > 889 || $ultimo < 0 || $ultimo > 999999999) {
            throw NotaFlowsConfiguracaoFiscalException::porCodigo('fiscal_incompleto', 422);
        }

        return $settings;
    }

    private function cnpjDoVenue(Venue $venue): string
    {
        $documento = $this->digitos($venue->tax_id);

        if (! $this->cnpjValido($documento)) {
            throw NotaFlowsConfiguracaoFiscalException::porCodigo('venue_sem_cnpj_valido', 422);
        }

        return $documento;
    }

    /**
     * @return array<string, mixed>
     */
    private function montarCorpo(VenueFiscalSettings $settings, string $cnpj): array
    {
        return [
            'cnpj' => $cnpj,
            'razao_social' => (string) $settings->razao_social,
            'nome_fantasia' => $this->textoOuNull($settings->nome_fantasia),
            'inscricao_estadual' => (string) $settings->inscricao_estadual,
            'crt' => (int) $settings->crt,
            'regime_pis_cofins' => $this->textoOuNull($settings->regime_pis_cofins),
            'uf' => (string) $settings->uf,
            'codigo_municipio' => (string) $settings->codigo_municipio,
            'municipio' => (string) $settings->municipio,
            'logradouro' => (string) $settings->logradouro,
            'numero' => (string) $settings->numero,
            'bairro' => (string) $settings->bairro,
            'complemento' => $this->textoOuNull($settings->complemento),
            'cep' => (string) $settings->cep,
            'telefone' => $this->textoOuNull($settings->telefone),
            'serie_nfce' => (int) ($settings->serie_nfce ?? 1),
            'ultimo_numero_nfce' => (int) ($settings->ultimo_numero_nfce ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $corpo
     */
    private function chaveEmitente(Venue $venue, array $corpo): string
    {
        $hash = substr(hash('sha256', $this->jsonCanonico($corpo)), 0, 12);

        return 'neurabar:emit:'.$venue->id.':'.$hash;
    }

    /**
     * JSON canônico: chaves associativas ordenadas recursivamente.
     *
     * @param  array<string, mixed>  $dados
     */
    private function jsonCanonico(array $dados): string
    {
        $ordenado = $this->ordenarChaves($dados);

        return json_encode($ordenado, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    private function ordenarChaves(array $dados): array
    {
        if (! array_is_list($dados)) {
            ksort($dados);
        }

        foreach ($dados as $chave => $valor) {
            if (is_array($valor)) {
                $dados[$chave] = $this->ordenarChaves($valor);
            }
        }

        return $dados;
    }

    private function repararSerie(
        NotaFlowsPrincipal $principal,
        Venue $venue,
        string $referencia,
        int $serie,
        int $ultimoNumero,
    ): void {
        $chave = 'neurabar:serie:'.$venue->id.':65:'.$serie;

        try {
            $this->api->criarSerie($principal, $referencia, $chave, 65, $serie, $ultimoNumero);
        } catch (NotaFlowsConflitoException $e) {
            if ($e->codigo() !== 'serie_ja_existe') {
                throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
            }

            try {
                $series = $this->api->listarSeries($principal, $referencia);
            } catch (NotaFlowsException $e2) {
                throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e2);
            }

            if ($this->serieNfceAtiva($series, $serie) === null) {
                throw NotaFlowsConfiguracaoFiscalException::porCodigo('serie_inconsistente', 409);
            }
        } catch (NotaFlowsException $e) {
            throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $emitentes
     * @return array<string, mixed>|null
     */
    private function emitentePorCnpj(array $emitentes, string $cnpj): ?array
    {
        foreach ($emitentes as $item) {
            if (! is_array($item)) {
                continue;
            }

            $referencia = $item['referencia'] ?? null;

            if (! is_string($referencia) || ! Str::isUuid($referencia)) {
                continue;
            }

            if ($this->digitos($item['cnpj'] ?? '') === $cnpj) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $emitentes
     * @return array<string, mixed>|null
     */
    private function emitenteConfirmado(array $emitentes, string $referencia, string $cnpj): ?array
    {
        foreach ($emitentes as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (($item['referencia'] ?? null) === $referencia
                && $this->digitos($item['cnpj'] ?? '') === $cnpj) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $series
     * @return array<string, mixed>|null
     */
    private function serieNfceAtiva(array $series, ?int $serieEsperada = null): ?array
    {
        foreach ($series as $item) {
            if (! is_array($item)) {
                continue;
            }

            if ((int) ($item['modelo'] ?? 0) !== 65 || (bool) ($item['ativa'] ?? false) !== true) {
                continue;
            }

            if ($serieEsperada !== null && (int) ($item['serie'] ?? -1) !== $serieEsperada) {
                continue;
            }

            return $item;
        }

        return null;
    }

    private function cnpjValido(string $documento): bool
    {
        if (strlen($documento) !== 14 || ! ctype_digit($documento)) {
            return false;
        }

        if (preg_match('/^(\d)\1{13}$/', $documento) === 1) {
            return false;
        }

        $digitos = array_map('intval', str_split($documento));

        $pesos1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $soma = 0;

        foreach ($pesos1 as $indice => $peso) {
            $soma += $digitos[$indice] * $peso;
        }

        $resto = $soma % 11;
        $dv1 = $resto < 2 ? 0 : 11 - $resto;

        if ($digitos[12] !== $dv1) {
            return false;
        }

        $pesos2 = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $soma = 0;

        foreach ($pesos2 as $indice => $peso) {
            $soma += $digitos[$indice] * $peso;
        }

        $resto = $soma % 11;
        $dv2 = $resto < 2 ? 0 : 11 - $resto;

        return $digitos[13] === $dv2;
    }

    private function digitos(mixed $valor): string
    {
        return preg_replace('/\D+/', '', (string) ($valor ?? '')) ?? '';
    }

    private function vazio(mixed $valor): bool
    {
        return $valor === null || (is_string($valor) && trim($valor) === '');
    }

    private function textoOuNull(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = (string) $valor;

        return trim($texto) === '' ? null : $texto;
    }
}
