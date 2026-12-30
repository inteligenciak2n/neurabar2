<?php

namespace App\Http\Controllers\Settings;

use App\Actions\NotaFlows\AlternarAmbienteEmitenteNotaFlowsAction;
use App\Actions\NotaFlows\AtualizarGatilhosNfceAction;
use App\Actions\NotaFlows\CadastrarEmitenteNotaFlowsAction;
use App\Actions\NotaFlows\ConsultarPendenciasCatalogoFiscalAction;
use App\Actions\NotaFlows\ConsultarSituacaoFiscalNotaFlowsAction;
use App\Actions\NotaFlows\DefinirCscNotaFlowsAction;
use App\Actions\NotaFlows\EnviarCertificadoNotaFlowsAction;
use App\Actions\NotaFlows\TestarCertificadoNotaFlowsAction;
use App\Actions\Settings\UpdateVenueFiscalSettingsAction;
use App\Enums\AmbienteFiscal;
use App\Enums\GatilhoEmissao;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\AlternarAmbienteFiscalRequest;
use App\Http\Requests\Settings\AtualizarGatilhosNfceRequest;
use App\Http\Requests\Settings\SendVenueFiscalCertificateRequest;
use App\Http\Requests\Settings\SetVenueFiscalCscRequest;
use App\Http\Requests\Settings\UpdateVenueFiscalSettingsRequest;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Support\NotaFlowsMensagensFiscais;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VenueFiscalController extends Controller
{
    /**
     * Campos locais enviados ao emitente (bloqueados após o cadastro, D-1).
     *
     * @var list<string>
     */
    private const CAMPOS_EMITENTE = [
        'razao_social',
        'nome_fantasia',
        'inscricao_estadual',
        'crt',
        'regime_pis_cofins',
        'uf',
        'codigo_municipio',
        'municipio',
        'logradouro',
        'numero',
        'bairro',
        'complemento',
        'cep',
        'telefone',
        'serie_nfce',
        'ultimo_numero_nfce',
    ];

    public function edit(
        ConsultarSituacaoFiscalNotaFlowsAction $situacaoAction,
        ConsultarPendenciasCatalogoFiscalAction $pendenciasCatalogoAction,
    ): Response {
        /** @var Venue $venue */
        $venue = app('tenant');

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->first();
        $pendenciasCatalogo = $pendenciasCatalogoAction->execute($settings);

        return Inertia::render('Settings/Fiscal', [
            'settings' => $this->propsSettings($settings),
            'cnpj' => $this->formatarCnpj($venue->tax_id),
            'emitente_cadastrado' => $settings !== null
                && is_string($settings->emitente_referencia)
                && $settings->emitente_referencia !== '',
            'certificado_valido_ate' => $settings?->certificado_valido_ate?->toDateString(),
            'certificadoAlerta' => $settings?->certificado_alerta_vencimento_em?->toIso8601String(),
            'csc_configurado' => $settings !== null && $settings->csc_configurado_em !== null,
            'situacao' => $situacaoAction->execute($venue),
            'vinculo_operavel' => $vinculo !== null && $vinculo->estado->operavel(),
            'catalogo_pendencias' => [
                'total' => $pendenciasCatalogo['total'],
                'venue' => $pendenciasCatalogo['venue'],
            ],
        ]);
    }

    public function update(
        UpdateVenueFiscalSettingsRequest $request,
        UpdateVenueFiscalSettingsAction $action,
    ): RedirectResponse {
        /** @var Venue $venue */
        $venue = app('tenant');

        $validated = $request->validated();
        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();

        if ($settings !== null
            && is_string($settings->emitente_referencia)
            && $settings->emitente_referencia !== ''
            && $this->dadosDoEmitenteAlterados($settings, $validated)) {
            return back()
                ->withInput($request->except(['senha', 'csc_codigo', 'arquivo', '_token', '_method']))
                ->withErrors([
                    'fiscal' => NotaFlowsMensagensFiscais::paraCodigo('fiscal_emitente_ja_cadastrado'),
                ]);
        }

        $action->execute($venue, $validated);

        return back()->with('success', 'Fiscal settings saved.');
    }

    public function emitente(
        Request $request,
        CadastrarEmitenteNotaFlowsAction $action,
    ): RedirectResponse {
        /** @var Venue $venue */
        $venue = app('tenant');

        try {
            $action->execute($venue);
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e, $request);
        }

        return back()->with('success', 'Fiscal issuer configured.');
    }

    public function certificado(
        SendVenueFiscalCertificateRequest $request,
        EnviarCertificadoNotaFlowsAction $action,
    ): RedirectResponse {
        /** @var Venue $venue */
        $venue = app('tenant');

        $arquivo = $request->file('arquivo');
        $conteudo = $arquivo !== null ? (string) $arquivo->get() : '';
        $senha = (string) $request->validated('senha');

        try {
            $action->execute($venue, $conteudo, $senha);
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e, $request);
        } finally {
            unset($conteudo, $senha);
        }

        return back()->with('success', 'Fiscal certificate configured.');
    }

    public function csc(
        SetVenueFiscalCscRequest $request,
        DefinirCscNotaFlowsAction $action,
    ): RedirectResponse {
        /** @var Venue $venue */
        $venue = app('tenant');

        $cscId = (string) $request->validated('csc_id');
        $cscCodigo = (string) $request->validated('csc_codigo');

        try {
            $action->execute($venue, $cscId, $cscCodigo);
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e, $request, ['id' => 'csc_id', 'codigo' => 'csc_codigo']);
        } finally {
            unset($cscCodigo);
        }

        return back()->with('success', 'Fiscal CSC configured.');
    }

    public function testarCertificado(Request $request, TestarCertificadoNotaFlowsAction $action): RedirectResponse
    {
        /** @var Venue $venue */
        $venue = app('tenant');

        try {
            $action->execute($venue);
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e, $request);
        }

        return back()->with('success', 'Fiscal certificate tested.');
    }

    public function ambiente(
        AlternarAmbienteFiscalRequest $request,
        AlternarAmbienteEmitenteNotaFlowsAction $action,
    ): RedirectResponse {
        /** @var Venue $venue */
        $venue = app('tenant');

        $validated = $request->validated();
        $ambiente = AmbienteFiscal::from((string) $validated['ambiente']);
        $confirmado = (bool) ($validated['confirmar'] ?? false);

        try {
            $resultado = $action->execute($venue, $ambiente, $confirmado);
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            return $this->falhar($e, $request);
        }

        $redirect = back()->with('success', 'Fiscal environment updated.');

        if ($ambiente === AmbienteFiscal::Producao) {
            $aviso = [
                'gatilhos_automaticos' => $resultado['gatilhos_automaticos'],
                'notas_nao_enviadas' => $resultado['notas_nao_enviadas'],
            ];

            $redirect->with('ambiente_aviso', $aviso);
            Inertia::flash('ambiente_aviso', $aviso);
        }

        return $redirect;
    }

    public function gatilhos(AtualizarGatilhosNfceRequest $request, AtualizarGatilhosNfceAction $action): RedirectResponse|JsonResponse
    {
        /** @var Venue $venue */
        $venue = app('tenant');

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first()
            ?? VenueFiscalSettings::query()->firstOrNew(['venue_id' => $venue->id]);

        if (! $settings->exists) {
            $settings->venue_id = $venue->id;
            $settings->save();
        }

        $validated = $request->validated();

        $settings = $action->execute(
            $settings,
            GatilhoEmissao::from((string) $validated['nfce_gatilho_salao']),
            GatilhoEmissao::from((string) $validated['nfce_gatilho_delivery']),
        );

        if ($request->expectsJson()) {
            return response()->json([
                'nfce_gatilho_salao' => $settings->nfce_gatilho_salao->value,
                'nfce_gatilho_delivery' => $settings->nfce_gatilho_delivery->value,
            ]);
        }

        return back()->with('success', 'NFC-e triggers saved.');
    }

    public function situacao(ConsultarSituacaoFiscalNotaFlowsAction $action): JsonResponse
    {
        /** @var Venue $venue */
        $venue = app('tenant');

        return response()->json($action->execute($venue));
    }

    /**
     * @return array<string, mixed>
     */
    private function propsSettings(?VenueFiscalSettings $settings): array
    {
        return [
            'razao_social' => $settings?->razao_social,
            'nome_fantasia' => $settings?->nome_fantasia,
            'inscricao_estadual' => $settings?->inscricao_estadual,
            'crt' => $settings?->crt,
            'regime_pis_cofins' => $settings?->regime_pis_cofins,
            'uf' => $settings?->uf,
            'codigo_municipio' => $settings?->codigo_municipio,
            'municipio' => $settings?->municipio,
            'logradouro' => $settings?->logradouro,
            'numero' => $settings?->numero,
            'bairro' => $settings?->bairro,
            'complemento' => $settings?->complemento,
            'cep' => $settings?->cep,
            'telefone' => $settings?->telefone,
            'serie_nfce' => $settings?->serie_nfce ?? 1,
            'ultimo_numero_nfce' => $settings?->ultimo_numero_nfce ?? 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function dadosDoEmitenteAlterados(VenueFiscalSettings $settings, array $validated): bool
    {
        foreach (self::CAMPOS_EMITENTE as $campo) {
            if (! array_key_exists($campo, $validated)) {
                continue;
            }

            if ($this->normalizarValorEmitente($campo, $validated[$campo])
                !== $this->normalizarValorEmitente($campo, $settings->getAttribute($campo))) {
                return true;
            }
        }

        return false;
    }

    private function normalizarValorEmitente(string $campo, mixed $valor): mixed
    {
        if ($valor === null) {
            return null;
        }

        if (in_array($campo, ['crt', 'serie_nfce', 'ultimo_numero_nfce'], true)) {
            return (int) $valor;
        }

        $texto = (string) $valor;

        return $texto === '' ? null : $texto;
    }

    private function formatarCnpj(mixed $taxId): ?string
    {
        $original = is_string($taxId) ? trim($taxId) : '';

        if ($original === '') {
            return null;
        }

        $digitos = preg_replace('/\D+/', '', $original) ?? '';

        if (strlen($digitos) !== 14) {
            return $original;
        }

        return sprintf(
            '%s.%s.%s/%s-%s',
            substr($digitos, 0, 2),
            substr($digitos, 2, 3),
            substr($digitos, 5, 3),
            substr($digitos, 8, 4),
            substr($digitos, 12, 2),
        );
    }

    private function falhar(
        NotaFlowsProvisionamentoException|NotaFlowsException $e,
        Request $request,
        array $mapaCampos = [],
    ): RedirectResponse {
        $codigo = $e instanceof NotaFlowsProvisionamentoException
            ? $e->codigo()
            : ($e->codigo() ?? 'erro_desconhecido');

        if (in_array($codigo, ['vinculo_inexistente', 'vinculo_em_estado_invalido'], true)) {
            $codigo = 'fiscal_vinculo_nao_operacional';
        }

        $erros = [];

        if ($e instanceof NotaFlowsException
            && in_array($e->status(), [400, 422], true)
            && $e->erros() !== []) {
            $camposValidos = [
                'razao_social',
                'nome_fantasia',
                'inscricao_estadual',
                'crt',
                'regime_pis_cofins',
                'uf',
                'codigo_municipio',
                'municipio',
                'logradouro',
                'numero',
                'bairro',
                'complemento',
                'cep',
                'telefone',
                'serie_nfce',
                'ultimo_numero_nfce',
                'arquivo',
                'senha',
                'csc_id',
                'csc_codigo',
            ];
            $mensagemCampo = NotaFlowsMensagensFiscais::paraCodigo('validacao_falhou');

            foreach (array_keys($e->erros()) as $campo) {
                $alvo = $mapaCampos[$campo] ?? $campo;

                if (in_array($alvo, $camposValidos, true)) {
                    $erros[$alvo] = $mensagemCampo;
                } else {
                    $erros['fiscal'] = $mensagemCampo;
                }
            }
        }

        if ($erros === []) {
            $erros['fiscal'] = NotaFlowsMensagensFiscais::paraCodigo($codigo);
        }

        $input = $request->except(['senha', 'csc_codigo', 'arquivo', '_token', '_method']);

        return back()->withInput($input)->withErrors($erros);
    }
}
