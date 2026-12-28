<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Enums\UserRole;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Validação do upload do certificado A1 (T3.3, D4).
 *
 * Referência do plano: SendVenueFiscalCertificateRequestTest.
 */
class SendVenueFiscalCertificateRequestTest extends TestCase
{
    use RefreshAllDatabases;

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => 'https://api.nota-flows.com/oauth/token',
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    /**
     * @return array{0: Venue, 1: VenueFiscalSettings}
     */
    private function venueComModuloEFiscal(): array
    {
        $venue = Venue::factory()->create([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ]);

        $this->loginAs(UserRole::Owner, $venue);

        CorporationModule::factory()->create([
            'corporation_id' => $venue->corporation_id,
            'module_code' => ModuleCode::FiscalNote->value,
            'status' => ModuleStatus::Active,
        ]);
        VenueModule::factory()->create([
            'venue_id' => $venue->id,
            'module_code' => ModuleCode::FiscalNote->value,
            'status' => ModuleStatus::Active,
        ]);

        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
        ]);

        $settings = VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venue->id]);

        Cache::flush();

        return [$venue, $settings];
    }

    public function test_extensao_e_tamanho(): void
    {
        [$venue, $settings] = $this->venueComModuloEFiscal();

        $this->post(route('settings.fiscal.certificado'), [
            'arquivo' => UploadedFile::fake()->createWithContent('certificado.txt', 'conteudo'),
            'senha' => 'Senha-XYZ',
        ])->assertSessionHasErrors('arquivo');

        $this->post(route('settings.fiscal.certificado'), [
            'arquivo' => UploadedFile::fake()->create('grande.pfx', 101, 'application/x-pkcs12'),
            'senha' => 'Senha-XYZ',
        ])->assertSessionHasErrors('arquivo');

        $this->assertSame([], $this->fake->requisicoes());

        $referencia = (string) Str::uuid();
        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsResposta(201, [
            'dados' => [
                'referencia' => $referencia,
                'titular_cnpj' => '11222333000181',
                'valido_ate' => '2030-12-31',
                'estado' => 'ativo',
            ],
        ]));

        $this->post(route('settings.fiscal.certificado'), [
            'arquivo' => UploadedFile::fake()->createWithContent('certificado.pfx', 'PFX-CONTEUDO'),
            'senha' => 'Senha-XYZ',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame($referencia, $settings->fresh()->certificado_referencia);
    }

    public function test_senha_nao_volta_no_flash(): void
    {
        $this->venueComModuloEFiscal();

        $this->post(route('settings.fiscal.certificado'), [
            'arquivo' => UploadedFile::fake()->createWithContent('certificado.txt', 'conteudo'),
            'senha' => 'SenhaSentinela!',
        ])->assertSessionHasErrors('arquivo');

        $old = session()->getOldInput();
        $this->assertArrayNotHasKey('senha', $old);
        $this->assertArrayNotHasKey('arquivo', $old);
        $this->assertArrayNotHasKey('csc_codigo', $old);
    }
}
