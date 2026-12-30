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
 * Situação fiscal ao vivo do venue (T3.7, D8; estendida na fase-10, T10.5/D2).
 *
 * Somente leitura: nunca grava estado local; falhas de leitura do provedor
 * viram `indisponivel=true` (nunca `pronto=true`). `pronto` vale para o
 * ambiente vigente do emitente e `producao` responde "posso virar para
 * produção?" independentemente do ambiente atual.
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
     *     certificado: array{ativo: bool, titular_cnpj: ?string, valido_ate: ?string, vencido: bool, testado_em: ?string},
     *     producao: array{pronto: bool, pendencias: list<string>},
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
            $base['producao'] = ['pronto' => false, 'pendencias' => ['vinculo']];

            return $base;
        }

        try {
            $emitentes = $this->api->listarEmitentes($principal);
            $certificados = $this->api->listarCertificados($principal);
        } catch (NotaFlowsException) {
            $base['indisponivel'] = true;
            $base['pendencias'] = ['indisponivel'];
            $base['producao'] = ['pronto' => false, 'pendencias' => ['indisponivel']];

            return $base;
        }

        $cnpjVenue = $this->digitos($venue->tax_id);
        $emitente = $this->localizarEmitente($emitentes, $settings, $cnpjVenue);

        $base = $this->aplicarEmitente($base, $emitente);
        $base = $this->aplicarCertificado($base, $certificados, $cnpjVenue);

        $pendenciasBase = [];

        if (! $base['emitente']['configurado'] || $base['emitente']['ativo'] !== true) {
            $pendenciasBase[] = 'emitente';
        }

        if (! $base['serie_nfce']['configurada']) {
            $pendenciasBase[] = 'serie_nfce';
        }

        if (! $base['csc']['configurado']) {
            $pendenciasBase[] = 'csc';
        }

        if (! $base['certificado']['ativo']) {
            $pendenciasBase[] = 'certificado';
        }

        if ($base['certificado']['ativo'] && $base['certificado']['vencido']) {
            $pendenciasBase[] = 'certificado_vencido';
        }

        $pendencias = $pendenciasBase;
        $ambienteAtual = $base['emitente']['ambiente'];
        $ambienteInesperado = false;

        if ($base['emitente']['configurado']) {
            if ($ambienteAtual === 'homologacao') {
                // Ambiente válido: checklist atual (sem selo extra).
            } elseif ($ambienteAtual === 'producao') {
                if ($base['certificado']['testado_em'] === null) {
                    $pendencias[] = 'certificado_nao_testado';
                }
            } else {
                $ambienteInesperado = true;
                $pendencias[] = 'ambiente_inesperado';
            }
        }

        $pendenciasProducao = $pendenciasBase;

        if ($base['certificado']['testado_em'] === null) {
            $pendenciasProducao[] = 'certificado_nao_testado';
        }

        if ($ambienteInesperado) {
            $pendenciasProducao[] = 'ambiente_inesperado';
        } elseif ($base['emitente']['configurado'] && $ambienteAtual !== 'producao') {
            $pendenciasProducao[] = 'ambiente_homologacao';
        }

        $base['pendencias'] = $pendencias;
        $base['pronto'] = $pendencias === [];
        $base['producao'] = [
            'pronto' => $pendenciasProducao === [],
            'pendencias' => $pendenciasProducao,
        ];

        return $base;
    }

    /**
     * @return array{
     *     pronto: bool,
     *     indisponivel: bool,
     *     emitente: array{configurado: bool, ativo: ?bool, ambiente: ?string},
     *     serie_nfce: array{configurada: bool, ultima: ?int},
     *     csc: array{configurado: bool},
     *     certificado: array{ativo: bool, titular_cnpj: ?string, valido_ate: ?string, vencido: bool, testado_em: ?string},
     *     producao: array{pronto: bool, pendencias: list<string>},
     *     pendencias: list<string>
     * }
     */
    private function resultadoVazio(): array
    {
        return [
            'pronto' => false,
            'indisponivel' => false,
            'emitente' => ['configurado' => false, 'ativo' => null, 'ambiente' => null],
            'serie_nfce' => ['configurada' => false, 'ultima' => null],
            'csc' => ['configurado' => false],
            'certificado' => [
                'ativo' => false,
                'titular_cnpj' => null,
                'valido_ate' => null,
                'vencido' => false,
                'testado_em' => null,
            ],
            'producao' => ['pronto' => false, 'pendencias' => []],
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
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>|null  $emitente
     * @return array<string, mixed>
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
     * @param  array<string, mixed>  $base
     * @param  list<array<string, mixed>>  $certificados
     * @return array<string, mixed>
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
        $testadoEm = is_string($ativo['testado_em'] ?? null) && trim($ativo['testado_em']) !== ''
            ? $ativo['testado_em']
            : null;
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
            'testado_em' => $testadoEm,
        ];

        return $base;
    }

    private function digitos(mixed $valor): string
    {
        return preg_replace('/\D+/', '', (string) ($valor ?? '')) ?? '';
    }
}
