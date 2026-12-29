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
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Envio do certificado A1 à NotaFlows sem persistir/logar PFX ou senha (T3.5, RD5).
 *
 * Recebe o conteúdo em string, envia em memória e grava somente metadados
 * não secretos; `unset` das variáveis no `finally`.
 */
final class EnviarCertificadoNotaFlowsAction
{
    public function __construct(
        private readonly NotaFlowsConfiguracaoFiscalApi $api,
        private readonly NotaFlowsCredencialResolver $resolver,
    ) {}

    /**
     * @return array{referencia: string, titular_cnpj: ?string, valido_ate: ?string, ja_configurado: bool}
     */
    public function execute(Venue $venue, string $conteudoPfx, string $senha): array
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

            $settings = $this->carregarSettingsComEmitente($venue);

            $principal = $this->resolver->principalDoVenue($venue);
            $cnpjVenue = $this->digitos($venue->tax_id);
            $chave = $this->chaveCertificado($venue, $conteudoPfx, $senha);

            $jaConfigurado = false;

            try {
                $resposta = $this->api->enviarCertificado($principal, $chave, $conteudoPfx, $senha);

                if ($resposta['estado'] !== 'ativo') {
                    throw NotaFlowsConfiguracaoFiscalException::porCodigo('certificado_nao_ativo', 422);
                }

                $referencia = $resposta['referencia'];
                $titularCnpj = $this->normalizarCnpj($resposta['titular_cnpj']);
                $validoAte = $resposta['valido_ate'];
            } catch (NotaFlowsConflitoException $e) {
                if ($e->codigo() !== 'certificado_ja_ativo') {
                    throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
                }

                try {
                    $certificados = $this->api->listarCertificados($principal);
                } catch (NotaFlowsException $e2) {
                    throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e2);
                }

                [$referencia, $titularCnpj, $validoAte] = $this->confirmarCertificadoAtivo($certificados, $cnpjVenue);
                $jaConfigurado = true;
            } catch (NotaFlowsException $e) {
                throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
            }

            $settings->forceFill([
                'certificado_referencia' => $referencia,
                'certificado_titular_cnpj' => $titularCnpj,
                'certificado_valido_ate' => $validoAte,
                'certificado_enviado_em' => now(),
                'certificado_alerta_vencimento_em' => null,
            ])->save();

            AuditLogger::record('notaflows.fiscal.certificado_enviado', $settings, null, [
                'certificado_referencia' => $referencia,
                'titular_cnpj' => $titularCnpj,
                'valido_ate' => $validoAte,
                'estado' => 'ativo',
            ]);

            Log::info('notaflows.fiscal.certificado_enviado', [
                'venue_id' => $venue->id,
                'etapa' => 'certificado',
                'codigo' => 'ok',
                'ja_configurado' => $jaConfigurado,
            ]);

            return [
                'referencia' => $referencia,
                'titular_cnpj' => $titularCnpj,
                'valido_ate' => $validoAte,
                'ja_configurado' => $jaConfigurado,
            ];
        } catch (NotaFlowsProvisionamentoException $e) {
            Log::warning('notaflows.fiscal.certificado_falhou', [
                'venue_id' => $venue->id,
                'etapa' => 'certificado',
                'codigo' => $e->codigo(),
                'ja_configurado' => false,
            ]);

            throw $e;
        } catch (NotaFlowsException $e) {
            Log::warning('notaflows.fiscal.certificado_falhou', [
                'venue_id' => $venue->id,
                'etapa' => 'certificado',
                'codigo' => $e->codigo() ?? 'erro_desconhecido',
                'ja_configurado' => false,
            ]);

            throw $e;
        } finally {
            unset($conteudoPfx, $senha);

            if ($adquiriu) {
                $lock->release();
            }
        }
    }

    private function carregarSettingsComEmitente(Venue $venue): VenueFiscalSettings
    {
        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();

        if ($settings === null
            || ! is_string($settings->emitente_referencia)
            || ! Str::isUuid($settings->emitente_referencia)) {
            throw NotaFlowsConfiguracaoFiscalException::porCodigo('fiscal_emitente_ausente', 409);
        }

        return $settings;
    }

    private function chaveCertificado(Venue $venue, string $conteudoPfx, string $senha): string
    {
        $pfxSha = hash('sha256', $conteudoPfx);
        $material = $pfxSha.'|'.$senha;
        $hmac = hash_hmac('sha256', $material, (string) config('app.key'));
        $hmac32 = substr($hmac, 0, 32);

        return 'neurabar:cert:'.$venue->id.':'.$hmac32;
    }

    /**
     * @param  list<array<string, mixed>>  $certificados
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function confirmarCertificadoAtivo(array $certificados, string $cnpjVenue): array
    {
        $temAtivo = false;

        foreach ($certificados as $item) {
            if (! is_array($item) || ($item['estado'] ?? null) !== 'ativo') {
                continue;
            }

            $referencia = $item['referencia'] ?? null;

            if (! is_string($referencia) || ! Str::isUuid($referencia)) {
                continue;
            }

            $temAtivo = true;
            $titular = is_string($item['titular_cnpj'] ?? null) ? $item['titular_cnpj'] : null;

            if ($cnpjVenue !== '' && $this->digitos($titular) === $cnpjVenue) {
                $validoAte = is_string($item['valido_ate'] ?? null) ? $item['valido_ate'] : null;

                return [$referencia, $this->normalizarCnpj($titular), $validoAte];
            }
        }

        if ($temAtivo) {
            throw NotaFlowsConfiguracaoFiscalException::porCodigo('certificado_cnpj_divergente', 409);
        }

        throw NotaFlowsConfiguracaoFiscalException::porCodigo('certificado_inconsistente', 409);
    }

    private function digitos(mixed $valor): string
    {
        return preg_replace('/\D+/', '', (string) ($valor ?? '')) ?? '';
    }

    private function normalizarCnpj(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $digitos = $this->digitos($valor);

        return $digitos === '' ? null : $digitos;
    }
}
