<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\NotaFlowsWebhookEventoStatus;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsWebhookEvento;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Comando de smoke do webhook: registrar/testar sem vazar segredo (T6.11).
 *
 * Referência do plano: NotaFlowsSmokeWebhookCommandTest.
 */
class NotaFlowsSmokeWebhookCommandTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
        Cache::flush();

        config([
            'notaflows.driver' => 'real',
            'notaflows.webhook.base_url' => 'https://neurabar.test',
            'notaflows.smoke.timeout_webhook_segundos' => 0,
        ]);
    }

    private function criarEvento(NotaFlowsOrganizacao $vinculo, ?array $dados = null): NotaFlowsWebhookEvento
    {
        $evento = new NotaFlowsWebhookEvento;
        $evento->forceFill([
            'origem_tipo' => 'vinculo',
            'origem_id' => (string) $vinculo->id,
            'evento' => 'nota.autorizada',
            'referencia' => (string) Str::uuid(),
            'dedup_hash' => hash('sha256', (string) Str::uuid()),
            'status' => NotaFlowsWebhookEventoStatus::Recebido,
            'dados_minimos' => $dados,
            'tentativas' => 0,
            'recebido_em' => now(),
        ])->save();

        return $evento->refresh();
    }

    public function test_registrar_e_testar_com_gateway_programado(): void
    {
        $venue = $this->criarVenueComFiscal();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $referenciaWebhook = (string) Str::uuid();
        $segredo = 'SEGREDO-SMOKE-WEBHOOK-XYZ';

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(201, [
            'dados' => ['referencia' => $referenciaWebhook, 'estado' => 'ativo'],
            'segredo_assinatura' => $segredo,
        ]));
        $this->fake->responder('POST', '/v1/webhooks/'.$referenciaWebhook.'/testar', new NotaFlowsResposta(202, []));

        $evento = $this->criarEvento($vinculo, ['valido_ate' => '2027-01-31']);

        $exit = Artisan::call('notaflows:smoke-webhook', [
            'venue' => $venue->id,
            '--registrar' => true,
            '--testar' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);
        $this->assertStringContainsString('registrar: ok', $saida);
        $this->assertStringContainsString('evento: nota.autorizada', $saida);
        $this->assertStringContainsString('referencia: '.$evento->referencia, $saida);
        $this->assertStringContainsString('chaves: evento,referencia,dados.valido_ate', $saida);
        $this->assertStringNotContainsString($segredo, $saida);
        $this->assertStringNotContainsString('2027-01-31', $saida);
        $this->assertStringNotContainsString('https://', $saida);

        $this->fake->afirmarEnviado('POST', '/v1/webhooks');
        $this->fake->afirmarEnviado('POST', '/v1/webhooks/'.$referenciaWebhook.'/testar');
    }

    public function test_recusa_com_driver_fake(): void
    {
        config(['notaflows.driver' => 'fake']);

        $exit = Artisan::call('notaflows:smoke-webhook', ['venue' => (string) Str::uuid()]);
        $saida = Artisan::output();

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('codigo: driver_fake', $saida);
    }

    public function test_recusa_sem_base_url(): void
    {
        config(['notaflows.webhook.base_url' => null]);

        $exit = Artisan::call('notaflows:smoke-webhook', ['venue' => (string) Str::uuid()]);
        $saida = Artisan::output();

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('codigo: webhook_base_url_ausente', $saida);
    }

    public function test_recusa_sem_vinculo_ativo(): void
    {
        $venue = Venue::factory()->create(['active' => true]);

        $exit = Artisan::call('notaflows:smoke-webhook', ['venue' => $venue->id]);
        $saida = Artisan::output();

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('codigo: vinculo_nao_ativo', $saida);
    }

    public function test_saida_nao_vaza_segredo_nem_corpo(): void
    {
        $venue = $this->criarVenueComFiscal();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $referenciaWebhook = (string) Str::uuid();
        $segredo = 'SEGREDO-SMOKE-NAO-VAZA-XYZ';

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(201, [
            'dados' => ['referencia' => $referenciaWebhook, 'estado' => 'ativo'],
            'segredo_assinatura' => $segredo,
        ]));

        $this->criarEvento($vinculo, ['valido_ate' => '2030-06-15']);

        $exit = Artisan::call('notaflows:smoke-webhook', [
            'venue' => $venue->id,
            '--registrar' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);
        $this->assertStringNotContainsString($segredo, $saida);
        $this->assertStringNotContainsString('2030-06-15', $saida);
        $this->assertStringNotContainsString('authorization', strtolower($saida));
        $this->assertStringNotContainsString('segredo', strtolower($saida));
        $this->assertStringContainsString('/api/notaflows/webhooks/vinculos/'.$vinculo->id, (string) $this->fake->requisicoes()[0]['corpo']['url']);
    }

    public function test_nota_sincroniza_e_baixa_mostrando_tipo_e_tamanho(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();

        $nota = FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $atendimento->id,
            'chave_idempotencia' => $venue->id.':'.$atendimento->id.':1',
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => now(),
        ]);

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'autorizada',
                'ambiente' => 'homologacao',
                'documentos' => ['xml' => true, 'pdf' => true],
            ],
        ]));
        $this->fake->responderArquivo(
            '/v1/nfce/'.$referencia.'/xml',
            new NotaFlowsArquivo('<nfce>CONTEUDO-XML</nfce>', 'application/xml'),
        );
        $this->fake->responderArquivo(
            '/v1/nfce/'.$referencia.'/pdf',
            new NotaFlowsArquivo('%PDF-1.4', 'application/pdf'),
        );

        $exit = Artisan::call('notaflows:smoke-webhook', [
            'venue' => $venue->id,
            '--nota' => (string) $nota->id,
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);
        $this->assertStringContainsString('xml: application/xml (', $saida);
        $this->assertStringContainsString('pdf: application/pdf (', $saida);
        $this->assertStringNotContainsString('CONTEUDO-XML', $saida);
    }
}
