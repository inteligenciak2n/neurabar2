<?php

namespace App\Http\Controllers\Api;

use App\Actions\NotaFlows\ReceberWebhookNotaFlowsAction;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receptor público dos webhooks da NotaFlows (T6.4, D1, D12).
 *
 * Corpo cru lido uma única vez; limite de tamanho verificado antes de qualquer
 * consulta ao banco; sem auth (a autoridade é o HMAC por vínculo/transferência).
 */
final class NotaFlowsWebhookController extends Controller
{
    public function __construct(private readonly ReceberWebhookNotaFlowsAction $action) {}

    public function vinculo(Request $request, string $vinculo): JsonResponse
    {
        return $this->receber($request, ReceberWebhookNotaFlowsAction::ORIGEM_VINCULO, $vinculo);
    }

    public function transferencia(Request $request, string $transferencia): JsonResponse
    {
        return $this->receber($request, ReceberWebhookNotaFlowsAction::ORIGEM_TRANSFERENCIA, $transferencia);
    }

    private function receber(Request $request, string $origemTipo, string $origemId): JsonResponse
    {
        $corpoCru = $request->getContent();
        $maximo = (int) config('notaflows.webhook.max_corpo_bytes', 262144);

        if (strlen($corpoCru) > $maximo) {
            return response()->json(['codigo' => 'corpo_grande_demais'], 413);
        }

        $assinatura = $request->header('X-Notaflows-Assinatura');

        if (is_array($assinatura)) {
            $assinatura = $assinatura[0] ?? null;
        }

        $resultado = $this->action->execute(
            $origemTipo,
            $origemId,
            $corpoCru,
            is_string($assinatura) ? $assinatura : null,
            now()->getTimestamp(),
        );

        return response()->json($resultado['corpo'], $resultado['http']);
    }
}
