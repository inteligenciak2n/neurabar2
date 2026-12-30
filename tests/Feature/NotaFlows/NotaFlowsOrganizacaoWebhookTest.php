<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\NotaFlowsWebhookEstado;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Segredo de webhook criptografado e oculto no vínculo (T6.2, D2, D3).
 *
 * Referência do plano: NotaFlowsOrganizacaoWebhookTest.
 */
class NotaFlowsOrganizacaoWebhookTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_segredo_criptografado_e_oculto(): void
    {
        $venue = Venue::factory()->create();
        $segredo = 'SEGREDO-WEBHOOK-VINCULO-XYZ';

        $vinculo = NotaFlowsOrganizacao::factory()->ativo()->comWebhookAtivo($segredo)->create([
            'venue_id' => $venue->id,
        ]);

        $this->assertSame(NotaFlowsWebhookEstado::Ativo, $vinculo->fresh()->webhook_estado);

        $array = $vinculo->fresh()->toArray();
        $this->assertArrayNotHasKey('webhook_segredo', $array);
        $this->assertStringNotContainsString($segredo, $vinculo->fresh()->toJson());

        $cru = DB::connection('saas')
            ->table('notaflows_organizacoes')
            ->where('id', $vinculo->id)
            ->value('webhook_segredo');

        $this->assertIsString($cru);
        $this->assertNotSame($segredo, $cru);
        $this->assertStringNotContainsString($segredo, $cru);
        $this->assertSame($segredo, Crypt::decryptString($cru));
        $this->assertSame($segredo, $vinculo->fresh()->webhook_segredo);

        $fillable = (new NotaFlowsOrganizacao)->getFillable();
        $this->assertContains('webhook_estado', $fillable);
        $this->assertContains('webhook_tentativa', $fillable);
        $this->assertNotContains('webhook_segredo', $fillable);
        $this->assertNotContains('webhook_referencia', $fillable);
        $this->assertNotContains('proxima_sincronizacao_em', $fillable);
    }
}
