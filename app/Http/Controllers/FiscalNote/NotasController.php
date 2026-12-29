<?php

namespace App\Http\Controllers\FiscalNote;

use App\Actions\NotaFlows\ReemitirNfceAction;
use App\Actions\NotaFlows\ReenviarEmissaoNfceAction;
use App\Actions\NotaFlows\SincronizarFiscalNoteManualAction;
use App\Actions\NotaFlows\SolicitarEmissaoNfceAction;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Http\Controllers\Controller;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Support\NotaFlows\NotaFlowsMensagensEmissao;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class NotasController extends Controller
{
    public function emitir(
        Attendance $attendance,
        Request $request,
        SolicitarEmissaoNfceAction $action,
    ): RedirectResponse|JsonResponse {
        try {
            $action->execute($attendance, 'manual', $request->user()?->id);
        } catch (EmissaoNfceNaoPermitidaException $e) {
            return $this->falhar($e, $request);
        }

        return redirect()->route('fiscal-note.index', [], 303);
    }

    public function reenviar(
        FiscalNote $fiscalNote,
        Request $request,
        ReenviarEmissaoNfceAction $action,
    ): RedirectResponse|JsonResponse {
        try {
            $action->execute($fiscalNote, (string) ($request->user()?->id ?? ''));
        } catch (EmissaoNfceNaoPermitidaException $e) {
            return $this->falhar($e, $request);
        }

        return redirect()->route('fiscal-note.index', [], 303);
    }

    public function reemitir(
        FiscalNote $fiscalNote,
        Request $request,
        ReemitirNfceAction $action,
    ): RedirectResponse|JsonResponse {
        try {
            $action->execute($fiscalNote, (string) ($request->user()?->id ?? ''));
        } catch (EmissaoNfceNaoPermitidaException $e) {
            return $this->falhar($e, $request);
        }

        return redirect()->route('fiscal-note.index', [], 303);
    }

    public function sincronizar(
        FiscalNote $fiscalNote,
        Request $request,
        SincronizarFiscalNoteManualAction $action,
    ): RedirectResponse|JsonResponse {
        try {
            $action->execute($fiscalNote, (string) ($request->user()?->id ?? ''));
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $status = $e->codigo() === 'provedor_indisponivel' ? 503 : 409;

            return $this->falharSincronizacao($e->codigo(), $status, $request);
        } catch (NotaFlowsProvisionamentoException) {
            return $this->falharSincronizacao('vinculo_indisponivel', 409, $request);
        }

        return redirect()->route('fiscal-note.index', [], 303);
    }

    private function falharSincronizacao(string $codigo, int $status, Request $request): RedirectResponse|JsonResponse
    {
        $mensagem = NotaFlowsMensagensEmissao::paraCodigo($codigo);

        if ($request->expectsJson()) {
            return response()->json([
                'codigo' => $codigo,
                'message' => $mensagem,
            ], $status);
        }

        return back()
            ->withErrors(['fiscal' => $mensagem])
            ->with('codigo', $codigo)
            ->with('message', $mensagem);
    }

    private function falhar(EmissaoNfceNaoPermitidaException $e, Request $request): RedirectResponse|JsonResponse
    {
        $codigo = $e->codigo();
        $mensagem = NotaFlowsMensagensEmissao::paraCodigo($codigo);

        if ($request->expectsJson()) {
            return response()->json([
                'codigo' => $codigo,
                'message' => $mensagem,
            ], 409);
        }

        return back()
            ->withErrors(['fiscal' => $mensagem])
            ->with('codigo', $codigo)
            ->with('message', $mensagem);
    }
}
