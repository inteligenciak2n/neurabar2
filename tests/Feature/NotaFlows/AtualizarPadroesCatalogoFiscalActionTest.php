<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AtualizarPadroesCatalogoFiscalAction;
use App\Models\AuditLog;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Padrões do catálogo fiscal do venue (T4.7, D2, D13).
 *
 * Referência do plano: AtualizarPadroesCatalogoFiscalActionTest.
 */
class AtualizarPadroesCatalogoFiscalActionTest extends TestCase
{
    use RefreshAllDatabases;

    private function action(): AtualizarPadroesCatalogoFiscalAction
    {
        return app(AtualizarPadroesCatalogoFiscalAction::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'ncm_padrao' => '21069090',
            'cfop_padrao' => '5102',
            'unidade_padrao' => 'UN',
            'origem_padrao' => 0,
            'csosn_padrao' => '102',
            'perfil_tributario_padrao' => 'padrao',
        ], $overrides);
    }

    public function test_cria_linha_quando_ausente(): void
    {
        $venue = Venue::factory()->create();

        $settings = $this->action()->execute($venue, $this->payload([
            'ncm_padrao' => '22030000',
            'cfop_padrao' => '5405',
            'unidade_padrao' => 'CX',
            'origem_padrao' => 1,
            'csosn_padrao' => '400',
            'perfil_tributario_padrao' => 'monofasico_pis_cofins',
        ]));

        $recarregado = VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->firstOrFail();

        $this->assertSame($recarregado->id, $settings->id);
        $this->assertSame('22030000', $recarregado->ncm_padrao);
        $this->assertSame('5405', $recarregado->cfop_padrao);
        $this->assertSame('CX', $recarregado->unidade_padrao);
        $this->assertSame(1, $recarregado->origem_padrao);
        $this->assertSame('400', $recarregado->csosn_padrao);
        $this->assertSame('monofasico_pis_cofins', $recarregado->perfil_tributario_padrao->value);
    }

    public function test_atualiza_sem_tocar_estado_do_emitente(): void
    {
        $venue = Venue::factory()->create();
        $settings = VenueFiscalSettings::factory()->completo()->comPadroesDoCatalogo('21069090')->create([
            'venue_id' => $venue->id,
        ]);
        $settings->forceFill(['csc_id' => '123456'])->save();

        $emitenteReferencia = (string) $settings->emitente_referencia;

        $this->action()->execute($venue, $this->payload([
            'ncm_padrao' => '22030000',
            'cfop_padrao' => '5405',
        ]));

        $recarregado = $settings->fresh();

        $this->assertSame($emitenteReferencia, $recarregado->emitente_referencia);
        $this->assertNotNull($recarregado->emitente_cadastrado_em);
        $this->assertSame('123456', $recarregado->csc_id);
        $this->assertSame('Bar Fiscal Ltda', $recarregado->razao_social);
        $this->assertSame(1, $recarregado->crt);
        $this->assertSame('22030000', $recarregado->ncm_padrao);
        $this->assertSame('5405', $recarregado->cfop_padrao);
    }

    public function test_audita_antes_e_depois(): void
    {
        $venue = Venue::factory()->create();
        $settings = VenueFiscalSettings::factory()->comPadroesDoCatalogo('21069090')->create([
            'venue_id' => $venue->id,
            'crt' => 1,
        ]);

        $this->action()->execute($venue, $this->payload([
            'ncm_padrao' => '22030000',
            'cfop_padrao' => '5405',
            'unidade_padrao' => 'CX',
            'origem_padrao' => 1,
            'csosn_padrao' => '400',
            'perfil_tributario_padrao' => 'monofasico_pis_cofins',
        ]));

        $log = AuditLog::query()
            ->where('action', 'notaflows.catalogo_fiscal.padroes_atualizados')
            ->where('auditable_id', $settings->id)
            ->latest('created_at')
            ->first();

        $this->assertNotNull($log);

        $esquema = [
            'ncm_padrao', 'cfop_padrao', 'unidade_padrao',
            'origem_padrao', 'csosn_padrao', 'perfil_tributario_padrao',
        ];

        $this->assertEqualsCanonicalizing($esquema, array_keys($log->before));
        $this->assertEqualsCanonicalizing($esquema, array_keys($log->after));

        $this->assertSame('21069090', $log->before['ncm_padrao']);
        $this->assertSame('5102', $log->before['cfop_padrao']);
        $this->assertSame('22030000', $log->after['ncm_padrao']);
        $this->assertSame('5405', $log->after['cfop_padrao']);
        $this->assertSame('400', $log->after['csosn_padrao']);
        $this->assertSame('monofasico_pis_cofins', $log->after['perfil_tributario_padrao']);
    }
}
