<?php

namespace App\Actions\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsConfiguracaoFiscalApi;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use Carbon\Carbon;
use Throwable;

/**
 * Situação fiscal ao vivo do venue (T3.7, D8).
 *
 * Somente leitura: nunca grava estado local; falhas de leitura do provedor
 * viram `indisponivel=true` (nunca `pronto=true`).
 */
final class ConsultarSituacaoFiscalNotaFlowsAction
{
    public function __construct(
        private readonly NotaFlowsConfiguracaoFiscalApi $api,
        private readonly NotaFlowsCredencialResolver $resolver,
    ) {}

    /**
     * @return array{
     *     pronto: bool,
     *     indisponivel: bool,
     *     emitente: array{configurado: bool, ativo: ?bool, ambiente: ?string},
     *     serie_nfce: array{configurada: bool, ultima: ?int},
     *     csc: array{configurado: bool},
     *     certificado: array{ativo: bool, titular_cnpj: ?string, valido_ate: ?string, vencido: bool},
     *     pendencias: list<string>
     * }
     */
    public function execute(Venue $venue): array
    {
        $base = $this->resultadoVazio();

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();

        try {
            $principal = $this->resolver->principalDoVenue($venue);
        } catch (NotaFlowsProvisionamentoException) {
            $base['pendencias'] = ['vinculo'];

            return $base;
        }

        try {
            $emitentes = $this->api->listarEmitentes($principal);
            $certificados = $this->api->listarCertificados($principal);
        } catch (NotaFlowsException) {
            $base['indisponivel'] = true;
            $base['pendencias'] = ['indisponivel'];

            return $base;
        }

        $cnpjVenue = $this->digitos($venue->tax_id);
        $emitente = $this->localizarEmitente($emitentes, $settings, $cnpjVenue);

        $base = $this->aplicarEmitente($base, $emitente);
        $base = $this->aplicarCertificado($base, $certificados, $cnpjVenue);

        $pendencias = [];

        if (! $base['emitente']['configurado'] || $base['emitente']['ativo'] !== true) {
            $pendencias[] = 'emitente';
        }

        if (! $base['serie_nfce']['configurada']) {
            $pendencias[] = 'serie_nfce';
        }

        if (! $base['csc']['configurado']) {
            $pendencias[] = 'csc';
        }

        if (! $base['certificado']['ativo']) {
            $pendencias[] = 'certificado';
        }

        if ($base['certificado']['ativo'] && $base['certificado']['vencido']) {
            $pendencias[] = 'certificado_vencido';
        }

        if ($base['emitente']['configurado'] && $base['emitente']['ambiente'] !== 'homologacao') {
            $pendencias[] = 'ambiente_inesperado';
        }

        $base['pendencias'] = $pendencias;
        $base['pronto'] = $pendencias === [];

        return $base;
    }

    /**
     * @return array{pronto: bool, indisponivel: bool, emitente: array{configurado: bool, ativo: ?bool, ambiente: ?string}, serie_nfce: array{configurada: bool, ultima: ?int}, csc: array{configurado: bool}, certificado: array{ativo: bool, titular_cnpj: ?string, valido_ate: ?string, vencido: bool}, pendencias: list<string>}
     */
    private function resultadoVazio(): array
    {
        return [
            'pronto' => false,
            'indisponivel' => false,
            'emitente' => ['configurado' => false, 'ativo' => null, 'ambiente' => null],
            'serie_nfce' => ['configurada' => false, 'ultima' => null],
            'csc' => ['configurado' => false],
            'certificado' => ['ativo' => false, 'titular_cnpj' => null, 'valido_ate' => null, 'vencido' => false],
            'pendencias' => [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $emitentes
     * @return array<string, mixed>|null
     */
    private function localizarEmitente(array $emitentes, ?VenueFiscalSettings $settings, string $cnpjVenue): ?array
    {
        $referenciaLocal = $settings?->emitente_referencia;

        if (is_string($referenciaLocal) && $referenciaLocal !== '') {
            foreach ($emitentes as $item) {
                if (is_array($item) && ($item['referencia'] ?? null) === $referenciaLocal) {
                    return $item;
                }
            }

            return null;
        }

        if ($cnpjVenue === '') {
            return null;
        }

        foreach ($emitentes as $item) {
            if (is_array($item) && $this->digitos($item['cnpj'] ?? '') === $cnpjVenue) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param  array{pronto: bool, indisponivel: bool, emitente: array{configurado: bool, ativo: ?bool, ambiente: ?string}, serie_nfce: array{configurada: bool, ultima: ?int}, csc: array{configurado: bool}, certificado: array{ativo: bool, titular_cnpj: ?string, valido_ate: ?string, vencido: bool}, pendencias: list<string>}  $base
     * @param  array<string, mixed>|null  $emitente
     * @return array{pronto: bool, indisponivel: bool, emitente: array{configurado: bool, ativo: ?bool, ambiente: ?string}, serie_nfce: array{configurada: bool, ultima: ?int}, csc: array{configurado: bool}, certificado: array{ativo: bool, titular_cnpj: ?string, valido_ate: ?string, vencido: bool}, pendencias: list<string>}
     */
    private function aplicarEmitente(array $base, ?array $emitente): array
    {
        if ($emitente === null) {
            return $base;
        }

        $ativo = $emitente['ativo'] ?? null;
        $ambiente = $emitente['ambiente'] ?? null;

        $base['emitente'] = [
            'configurado' => true,
            'ativo' => is_bool($ativo) ? $ativo : null,
            'ambiente' => is_string($ambiente) && $ambiente !== '' ? $ambiente : null,
        ];

        $series = $emitente['series'] ?? null;

        if (is_array($series)) {
            foreach ($series as $serie) {
                if (! is_array($serie)) {
                    continue;
                }

                if ((int) ($serie['modelo'] ?? 0) !== 65 || (bool) ($serie['ativa'] ?? false) !== true) {
                    continue;
                }

                $ultimo = $serie['ultimo_numero'] ?? null;

                $base['serie_nfce'] = [
                    'configurada' => true,
                    'ultima' => is_numeric($ultimo) ? (int) $ultimo : null,
                ];

                break;
            }
        }

        $base['csc'] = ['configurado' => ($emitente['csc_configurado'] ?? false) === true];

        return $base;
    }

    /**
     * @param  array{pronto: bool, indisponivel: bool, emitente: array{configurado: bool, ativo: ?bool, ambiente: ?string}, serie_nfce: array{configurada: bool, ultima: ?int}, csc: array{configurado: bool}, certificado: array{ativo: bool, titular_cnpj: ?string, valido_ate: ?string, vencido: bool}, pendencias: list<string>}  $base
     * @param  list<array<string, mixed>>  $certificados
     * @return array{pronto: bool, indisponivel: bool, emitente: array{configurado: bool, ativo: ?bool, ambiente: ?string}, serie_nfce: array{configurada: bool, ultima: ?int}, csc: array{configurado: bool}, certificado: array{ativo: bool, titular_cnpj: ?string, valido_ate: ?string, vencido: bool}, pendencias: list<string>}
     */
    private function aplicarCertificado(array $base, array $certificados, string $cnpjVenue): array
    {
        $ativo = null;
        $primeiroAtivo = null;

        foreach ($certificados as $item) {
            if (! is_array($item) || ($item['estado'] ?? null) !== 'ativo') {
                continue;
            }

            $primeiroAtivo ??= $item;
            $titular = is_string($item['titular_cnpj'] ?? null) ? $item['titular_cnpj'] : null;

            if ($cnpjVenue !== '' && $this->digitos($titular) === $cnpjVenue) {
                $ativo = $item;
                break;
            }
        }

        if ($ativo === null) {
            $ativo = $primeiroAtivo;
        }

        if ($ativo === null) {
            return $base;
        }

        $titular = is_string($ativo['titular_cnpj'] ?? null) ? $ativo['titular_cnpj'] : null;
        $validoAte = is_string($ativo['valido_ate'] ?? null) && $ativo['valido_ate'] !== '' ? $ativo['valido_ate'] : null;
        $vencido = false;

        if ($validoAte === null) {
            $vencido = true;
        } else {
            try {
                $vencido = Carbon::parse($validoAte)->toDateString() < now()->toDateString();
            } catch (Throwable) {
                $vencido = true;
            }
        }

        $base['certificado'] = [
            'ativo' => true,
            'titular_cnpj' => $titular,
            'valido_ate' => $validoAte,
            'vencido' => $vencido,
        ];

        return $base;
    }

    private function digitos(mixed $valor): string
    {
        return preg_replace('/\D+/', '', (string) ($valor ?? '')) ?? '';
    }
}
