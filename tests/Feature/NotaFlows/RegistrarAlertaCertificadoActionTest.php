<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\RegistrarAlertaCertificadoAction;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Alerta de vencimento de certificado sem renovar (T6.6, D11).
 *
 * Referência do plano: RegistrarAlertaCertificadoActionTest.
 */
class RegistrarAlertaCertificadoActionTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_valido_ate_invalido_so_sinaliza(): void
    {
        $venue = Venue::factory()->create(['active' => true]);
        $settings = VenueFiscalSettings::factory()->create([
            'venue_id' => $venue->id,
            'certificado_valido_ate' => '2026-06-30',
            'certificado_alerta_vencimento_em' => null,
        ]);

        app(RegistrarAlertaCertificadoAction::class)->execute($venue, 'data-invalida');

        $settings->refresh();
        $this->assertNotNull($settings->certificado_alerta_vencimento_em);
        $this->assertSame('2026-06-30', $settings->certificado_valido_ate?->toDateString());
    }

    public function test_valido_ate_valido_atualiza_data(): void
    {
        $venue = Venue::factory()->create(['active' => true]);
        $settings = VenueFiscalSettings::factory()->create([
            'venue_id' => $venue->id,
            'certificado_valido_ate' => '2026-06-30',
        ]);

        app(RegistrarAlertaCertificadoAction::class)->execute($venue, '2027-02-28');

        $settings->refresh();
        $this->assertNotNull($settings->certificado_alerta_vencimento_em);
        $this->assertSame('2027-02-28', $settings->certificado_valido_ate?->toDateString());
    }

    public function test_venue_sem_settings_e_noop(): void
    {
        $venue = Venue::factory()->create(['active' => true]);

        app(RegistrarAlertaCertificadoAction::class)->execute($venue, '2027-02-28');

        $this->assertSame(0, VenueFiscalSettings::query()->where('venue_id', $venue->id)->count());
    }
}
