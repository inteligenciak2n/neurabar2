<?php

namespace App\Http\Controllers\FiscalNote;

use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConexaoException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Http\Controllers\Controller;
use App\Models\Fiscal\FiscalNote;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsNotasApi;
use App\Support\NotaFlows\NotaFlowsMensagensEmissao;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Download de XML/PDF sob demanda via proxy (T6.8, D6).
 *
 * Nunca persiste o documento nem expõe URL assinada ao navegador; a URL é
 * seguida pelo cliente HTTP sem repassar `Authorization` a outro host.
 */
final class NotaDocumentoController extends Controller
{
    public function xml(
        FiscalNote $fiscalNote,
        Request $request,
        NotaFlowsNotasApi $api,
        NotaFlowsCredencialResolver $resolver,
    ): Response|JsonResponse|RedirectResponse {
        return $this->baixar($fiscalNote, 'xml', $request, $api, $resolver);
    }

    public function pdf(
        FiscalNote $fiscalNote,
        Request $request,
        NotaFlowsNotasApi $api,
        NotaFlowsCredencialResolver $resolver,
    ): Response|JsonResponse|RedirectResponse {
        return $this->baixar($fiscalNote, 'pdf', $request, $api, $resolver);
    }

    private function baixar(
        FiscalNote $fiscalNote,
        string $tipo,
        Request $request,
        NotaFlowsNotasApi $api,
        NotaFlowsCredencialResolver $resolver,
    ): Response|JsonResponse|RedirectResponse {
        if (! $this->disponivel($fiscalNote, $tipo)) {
            return $this->erro('documento_indisponivel', 409, $request);
        }

        try {
            $principal = $resolver->principalDoVenue(app('tenant'));
            $arquivo = $tipo === 'xml'
                ? $api->baixarXml($principal, (string) $fiscalNote->referencia)
                : $api->baixarPdf($principal, (string) $fiscalNote->referencia);
        } catch (NotaFlowsNaoEncontradoException) {
            return $this->erro('documento_indisponivel', 409, $request);
        } catch (NotaFlowsProtocoloException) {
            return $this->erro('documento_resposta_invalida', 502, $request);
        } catch (NotaFlowsLimiteException|NotaFlowsServidorException|NotaFlowsConexaoException|NotaFlowsAutenticacaoException) {
            return $this->erro('documento_temporariamente_indisponivel', 503, $request, ['Retry-After' => '10']);
        } catch (NotaFlowsProvisionamentoException) {
            return $this->erro('vinculo_indisponivel', 409, $request);
        }

        AuditLogger::record('fiscal_note.documento_baixado', $fiscalNote, null, [
            'tipo' => $tipo,
        ]);

        $base = $fiscalNote->numero !== null ? (string) $fiscalNote->numero : (string) $fiscalNote->referencia;
        $nome = preg_replace('/[^A-Za-z0-9._-]/', '', 'nfce-'.$base.'.'.$tipo) ?: 'nfce.'.$tipo;

        return response($arquivo->conteudo, 200)
            ->header('Content-Type', $arquivo->contentType)
            ->header('Content-Disposition', 'attachment; filename="'.$nome.'"')
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    private function disponivel(FiscalNote $nota, string $tipo): bool
    {
        if ($nota->referencia === null) {
            return false;
        }

        if (! in_array($nota->estado, [
            FiscalNoteEstado::Autorizada,
            FiscalNoteEstado::Cancelada,
            FiscalNoteEstado::EmContingencia,
        ], true)) {
            return false;
        }

        return $tipo === 'xml' ? (bool) $nota->documento_xml : (bool) $nota->documento_pdf;
    }

    /**
     * @param  array<string, string>  $cabecalhos
     */
    private function erro(string $codigo, int $status, Request $request, array $cabecalhos = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['codigo' => $codigo], $status, $cabecalhos);
        }

        return redirect()->back()
            ->withErrors(['fiscal' => NotaFlowsMensagensEmissao::paraCodigo($codigo)])
            ->with('codigo', $codigo);
    }
}
