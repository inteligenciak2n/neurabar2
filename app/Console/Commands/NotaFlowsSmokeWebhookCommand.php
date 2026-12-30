<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\RegistrarWebhookNotaFlowsAction;
use App\Actions\NotaFlows\SincronizarFiscalNoteAction;
use App\Enums\NotaFlowsWebhookEstado;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsWebhookEvento;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsNotasApi;
use App\Services\NotaFlows\NotaFlowsWebhooksApi;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Sleep;
use Illuminate\Support\Str;

/**
 * Smoke manual do webhook ponta a ponta em homologação (T6.11, D5, D6, P1).
 *
 * Nunca imprime segredo, corpo ou URL assinada: só ids, códigos, chaves e
 * Content-Type/tamanho dos documentos.
 */
class NotaFlowsSmokeWebhookCommand extends Command
{
    protected $signature = 'notaflows:smoke-webhook
                            {venue : UUID do venue}
                            {--registrar : Registra/recria o webhook do vínculo}
                            {--testar : Dispara o teste de entrega do webhook e aguarda um evento}
                            {--nota= : UUID da FiscalNote para consultar, sincronizar e baixar XML/PDF}';

    protected $description = 'Smoke manual do webhook da NotaFlows em homologação (registro, evento de teste e download).';

    public function handle(): int
    {
        if ($this->laravel->environment('production')) {
            return $this->falharLocal('ambiente_proibido', 'Webhook smoke cannot run in production.');
        }

        $driver = config('notaflows.driver');

        if ($driver === 'fake'
            || ((blank($driver)) && $this->laravel->environment(['local', 'testing']))) {
            return $this->falharLocal('driver_fake', 'Webhook smoke requires the real NotaFlows driver.');
        }

        $baseUrl = config('notaflows.webhook.base_url');

        if (! is_string($baseUrl) || ! str_starts_with(trim($baseUrl), 'https://')) {
            return $this->falharLocal('webhook_base_url_ausente', 'NOTA_FLOWS_WEBHOOK_BASE_URL must be an https URL.');
        }

        $venueId = (string) $this->argument('venue');

        if (! Str::isUuid($venueId)) {
            return $this->falharLocal('venue_invalido', 'Invalid venue UUID.');
        }

        $venue = Venue::query()->find($venueId);

        if ($venue === null) {
            return $this->falharLocal('venue_invalido', 'Venue not found.');
        }

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->first();

        if ($vinculo === null || ! $vinculo->estado->operavel()) {
            return $this->falharLocal('vinculo_nao_ativo', 'The venue has no active NotaFlows link.');
        }

        if ($this->option('registrar')) {
            try {
                $vinculo = app(RegistrarWebhookNotaFlowsAction::class)->execute($vinculo);
            } catch (NotaFlowsException|NotaFlowsProvisionamentoException $e) {
                return $this->falharNotaFlows($e);
            }

            if ($vinculo->webhook_estado !== NotaFlowsWebhookEstado::Ativo) {
                return $this->falharLocal(
                    $vinculo->webhook_ultimo_erro_codigo ?? 'webhook_nao_registrado',
                    'Webhook was not activated.',
                );
            }

            $this->line('registrar: ok');
        }

        if ($this->option('testar')) {
            $referencia = $vinculo->webhook_referencia;

            if (! is_string($referencia) || ! Str::isUuid($referencia)) {
                return $this->falharLocal('webhook_nao_registrado', 'The link has no registered webhook reference.');
            }

            try {
                $principal = app(NotaFlowsCredencialResolver::class)->principalDoVenue($venue);
                app(NotaFlowsWebhooksApi::class)->testar($principal, $referencia);
            } catch (NotaFlowsException|NotaFlowsProvisionamentoException $e) {
                return $this->falharNotaFlows($e);
            }

            $evento = $this->aguardarEvento($vinculo);

            if ($evento === null) {
                return $this->falharLocal('evento_nao_recebido', 'No webhook event was received within the wait window.');
            }

            $this->line('evento: '.($evento->evento ?? '-'));
            $this->line('referencia: '.($evento->referencia ?? '-'));
            $this->line('chaves: '.$this->chavesDoEvento($evento));
        }

        $notaId = $this->option('nota');

        if (is_string($notaId) && trim($notaId) !== '') {
            return $this->executarNota($venue, trim($notaId));
        }

        return self::SUCCESS;
    }

    private function aguardarEvento(NotaFlowsOrganizacao $vinculo): ?NotaFlowsWebhookEvento
    {
        $limite = max(0, (int) config('notaflows.smoke.timeout_webhook_segundos', 60));
        $inicio = now();

        while (true) {
            $evento = NotaFlowsWebhookEvento::query()
                ->where('origem_tipo', 'vinculo')
                ->where('origem_id', (string) $vinculo->id)
                ->orderByDesc('recebido_em')
                ->orderByDesc('id')
                ->first();

            if ($evento !== null) {
                return $evento;
            }

            if ($inicio->diffInSeconds(now()) >= $limite) {
                return null;
            }

            Sleep::for(1)->second();
        }
    }

    private function chavesDoEvento(NotaFlowsWebhookEvento $evento): string
    {
        $chaves = [];

        if ($evento->evento !== null) {
            $chaves[] = 'evento';
        }

        if ($evento->referencia !== null) {
            $chaves[] = 'referencia';
        }

        if (is_array($evento->dados_minimos)) {
            foreach (array_keys($evento->dados_minimos) as $chave) {
                $chaves[] = 'dados.'.(is_string($chave) ? $chave : 'valor');
            }
        }

        return $chaves === [] ? '-' : implode(',', $chaves);
    }

    private function executarNota(Venue $venue, string $notaId): int
    {
        if (! Str::isUuid($notaId)) {
            return $this->falharLocal('nota_invalida', 'Invalid FiscalNote UUID.');
        }

        return (int) app(ExecutarNoContextoDoVenue::class)->executar($venue, function () use ($venue, $notaId): int {
            $nota = FiscalNote::query()->whereKey($notaId)->first();

            if ($nota === null) {
                return $this->falharLocal('nota_inexistente', 'FiscalNote not found for this venue.');
            }

            if ($nota->referencia === null) {
                return $this->falharLocal('nota_sem_referencia', 'The FiscalNote has no provider reference.');
            }

            try {
                $principal = app(NotaFlowsCredencialResolver::class)->principalDoVenue($venue);
                $notasApi = app(NotaFlowsNotasApi::class);
                $sincronizada = app(SincronizarFiscalNoteAction::class)->execute((string) $nota->referencia, 'manual');
            } catch (NotaFlowsException|NotaFlowsProvisionamentoException $e) {
                return $this->falharNotaFlows($e);
            }

            $nota = $sincronizada ?? $nota->fresh();

            if ($nota === null) {
                return $this->falharLocal('nota_inexistente', 'FiscalNote not found after synchronization.');
            }

            $this->line('estado: '.($nota->estado?->value ?? '-'));

            try {
                if (! $nota->documento_xml) {
                    return $this->falharLocal('xml_indisponivel', 'XML is not available for this note.');
                }

                $xml = $notasApi->baixarXml($principal, (string) $nota->referencia);
                $this->line('xml: '.$xml->contentType.' ('.strlen($xml->conteudo).' bytes)');

                if (! $nota->documento_pdf) {
                    return $this->falharLocal('pdf_indisponivel', 'PDF is not available for this note.');
                }

                $pdf = $notasApi->baixarPdf($principal, (string) $nota->referencia);
                $this->line('pdf: '.$pdf->contentType.' ('.strlen($pdf->conteudo).' bytes)');
            } catch (NotaFlowsException|NotaFlowsProvisionamentoException $e) {
                return $this->falharNotaFlows($e);
            }

            return self::SUCCESS;
        });
    }

    private function falharNotaFlows(NotaFlowsException|NotaFlowsProvisionamentoException $e): int
    {
        $codigo = $e instanceof NotaFlowsException
            ? ($e->codigo() ?? 'erro_desconhecido')
            : $e->codigo();

        $this->line('codigo: '.$codigo);

        if ($e instanceof NotaFlowsException) {
            $this->line('status: '.($e->status() ?? '-'));
        }

        return self::FAILURE;
    }

    private function falharLocal(string $codigo, string $mensagem): int
    {
        $this->line($mensagem);
        $this->line('codigo: '.$codigo);

        return self::FAILURE;
    }
}
