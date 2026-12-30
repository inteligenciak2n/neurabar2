<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Contexto do venue em job/comando restaurado ao fim (T5.5, D11).
 *
 * Referência do plano: ExecutarNoContextoDoVenueTest.
 */
class ExecutarNoContextoDoVenueTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_dispatch_sincrono_preserva_contexto_da_requisição(): void
    {
        $venueA = $this->criarVenueComFiscal();
        $contextoAntes = [
            app('tenant')->id,
            app('operational_connection'),
            app('operational_is_dedicated'),
        ];

        $venueB = Venue::factory()->create(['tax_id' => '22.333.444/0001-90', 'active' => true]);
        $venueB->corporation->update(['self_connection' => 'operation_default_2']);

        $dentro = app(ExecutarNoContextoDoVenue::class)->executar($venueB, function (): array {
            return [
                app('tenant')->id,
                app('operational_connection'),
                app('operational_is_dedicated'),
            ];
        });

        $this->assertSame($venueB->id, $dentro[0]);
        $this->assertSame('operation_default_2', $dentro[1]);
        $this->assertFalse($dentro[2]);
        $this->assertSame($contextoAntes, [
            app('tenant')->id,
            app('operational_connection'),
            app('operational_is_dedicated'),
        ]);

        // Job sync dentro da "requisição" do venue A roda no contexto do venue C e restaura A.
        $venueC = Venue::factory()->create(['tax_id' => '33.444.555/0001-01', 'active' => true]);
        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venueC->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-CONTEXTO-XYZ',
        ]);
        VenueFiscalSettings::factory()->completo()->comPadroesDoCatalogo()->create([
            'venue_id' => $venueC->id,
            'crt' => 1,
            'serie_nfce' => 1,
        ]);

        $atendimento = $this->criarComandaFechadaPaga($venueC);
        $nota = $this->criarNota($venueC, $atendimento);

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        EmitirNfceJob::dispatch($venueC->id, $nota->id);

        $this->assertSame(FiscalNoteEstado::Pendente, $nota->fresh()->estado);
        $this->assertSame($contextoAntes, [
            app('tenant')->id,
            app('operational_connection'),
            app('operational_is_dedicated'),
        ]);
        $this->assertSame(1, count($this->fake->requisicoes()));
    }

    public function test_job_que_falha_restaura_contexto(): void
    {
        $venueA = $this->criarVenueComFiscal();
        $venueB = Venue::factory()->create(['tax_id' => '44.555.666/0001-12', 'active' => true]);
        $venueB->corporation->update(['self_connection' => 'operation_default_2']);

        $capturado = null;

        try {
            app(ExecutarNoContextoDoVenue::class)->executar($venueB, function () use (&$capturado): void {
                $capturado = [app('tenant')->id, app('operational_connection')];

                throw new RuntimeException('falha no job');
            });
            $this->fail('Deveria propagar a exceção.');
        } catch (RuntimeException $e) {
            $this->assertSame('falha no job', $e->getMessage());
        }

        $this->assertSame([$venueB->id, 'operation_default_2'], $capturado);
        $this->assertSame($venueA->id, app('tenant')->id);
        $this->assertSame('operation_default_1', app('operational_connection'));
    }

    public function test_sem_contexto_anterior_desvincula_ao_fim(): void
    {
        foreach (['tenant', 'operational_connection', 'operational_is_dedicated'] as $chave) {
            app()->forgetInstance($chave);
        }

        $venue = Venue::factory()->create(['tax_id' => '55.666.777/0001-23', 'active' => true]);
        $dentro = null;

        app(ExecutarNoContextoDoVenue::class)->executar($venue, function () use (&$dentro): void {
            $dentro = [
                app()->bound('tenant'),
                app('tenant')->id,
                app()->bound('operational_connection'),
                app('operational_connection'),
                app()->bound('operational_is_dedicated'),
            ];
        });

        $this->assertSame([true, $venue->id, true, 'operation_default_1', true], $dentro);
        $this->assertFalse(app()->bound('tenant'));
        $this->assertFalse(app()->bound('operational_connection'));
        $this->assertFalse(app()->bound('operational_is_dedicated'));
    }
}
