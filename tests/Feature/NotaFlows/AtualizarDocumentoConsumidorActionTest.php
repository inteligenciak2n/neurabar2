<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Tenant\Venue;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Correção do documento do consumidor só em nota rejeitada mais recente (T11.4, D6, D7).
 *
 * Referência do plano: AtualizarDocumentoConsumidorActionTest.
 */
class AtualizarDocumentoConsumidorActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    /**
     * @return array{venue: Venue, attendance: Attendance, nota: FiscalNote}
     */
    private function prepararNota(
        FiscalNoteEstado $estado = FiscalNoteEstado::Rejeitada,
        int $tentativa = 1,
        UserRole $role = UserRole::Owner,
        ?string $documento = null,
    ): array {
        $venue = $this->criarVenueComFiscal($role);
        $attendance = $this->criarComandaFechadaPaga($venue);

        if ($documento !== null) {
            $attendance->update(['customer_document' => $documento]);
        }

        $nota = $this->criarNota($venue, $attendance, [
            'tentativa' => $tentativa,
            'estado' => $estado,
            'referencia' => (string) Str::uuid(),
        ]);

        return ['venue' => $venue, 'attendance' => $attendance->fresh(), 'nota' => $nota];
    }

    public function test_so_edita_nota_rejeitada(): void
    {
        foreach ([FiscalNoteEstado::Autorizada, FiscalNoteEstado::Pendente, FiscalNoteEstado::Aguardando] as $estado) {
            $ctx = $this->prepararNota($estado);

            $resposta = $this->patchJson(route('fiscal-note.documento-consumidor', $ctx['nota']->id), [
                'customer_document' => '52998224725',
            ]);

            $resposta->assertStatus(409)->assertJson(['codigo' => 'documento_nao_editavel']);
            $this->assertNull($ctx['attendance']->fresh()->customer_document);
        }
    }

    public function test_recusa_nota_que_nao_e_a_mais_recente(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);
        $attendance = $this->criarComandaFechadaPaga($venue);

        $nota1 = $this->criarNota($venue, $attendance, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Rejeitada,
            'referencia' => (string) Str::uuid(),
        ]);
        $this->criarNota($venue, $attendance, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Rejeitada,
            'referencia' => (string) Str::uuid(),
        ]);

        $this->patchJson(route('fiscal-note.documento-consumidor', $nota1->id), [
            'customer_document' => '52998224725',
        ])->assertStatus(409)->assertJson(['codigo' => 'documento_nao_editavel']);

        $this->assertNull($attendance->fresh()->customer_document);
    }

    public function test_documento_invalido_e_barrado(): void
    {
        $ctx = $this->prepararNota();

        $resposta = $this->patchJson(route('fiscal-note.documento-consumidor', $ctx['nota']->id), [
            'customer_document' => '123.456.789-00',
        ]);

        $resposta->assertStatus(422)->assertJsonValidationErrors(['customer_document']);
        $this->assertStringNotContainsString('12345678900', (string) json_encode($resposta->json()));
        $this->assertNull($ctx['attendance']->fresh()->customer_document);
    }

    public function test_papel_sem_permissao_recebe_403(): void
    {
        $ctx = $this->prepararNota(role: UserRole::Attendant);

        $this->patchJson(route('fiscal-note.documento-consumidor', $ctx['nota']->id), [
            'customer_document' => '52998224725',
        ])->assertStatus(403);

        $this->assertNull($ctx['attendance']->fresh()->customer_document);
    }

    public function test_auditoria_nao_contem_documento(): void
    {
        $ctx = $this->prepararNota(documento: '52998224725');

        $this->patch(route('fiscal-note.documento-consumidor', $ctx['nota']->id), [
            'customer_document' => '11.222.333/0001-81',
        ])->assertRedirect(route('fiscal-note.index'))->assertStatus(303);

        $this->assertSame('11222333000181', $ctx['attendance']->fresh()->customer_document);

        $auditoria = AuditLog::query()
            ->where('action', 'notaflows.nfce.documento_consumidor_atualizado')
            ->latest()
            ->first();

        $this->assertNotNull($auditoria);
        $this->assertEquals(['tem_documento' => true, 'tipo' => 'cpf'], $auditoria->before);
        $this->assertEquals(['tem_documento' => true, 'tipo' => 'cnpj'], $auditoria->after);

        $serializado = (string) json_encode([$auditoria->before, $auditoria->after]);
        $this->assertStringNotContainsString('52998224725', $serializado);
        $this->assertStringNotContainsString('11222333000181', $serializado);
        $this->assertStringNotContainsString('529.982.247-25', $serializado);
        $this->assertStringNotContainsString('11.222.333/0001-81', $serializado);

        $this->patchJson(route('fiscal-note.documento-consumidor', $ctx['nota']->id), [
            'customer_document' => null,
        ])->assertStatus(200);

        $this->assertNull($ctx['attendance']->fresh()->customer_document);

        $limpeza = AuditLog::query()
            ->where('action', 'notaflows.nfce.documento_consumidor_atualizado')
            ->latest()
            ->first();

        $this->assertEquals(['tem_documento' => true, 'tipo' => 'cnpj'], $limpeza->before);
        $this->assertEquals(['tem_documento' => false, 'tipo' => null], $limpeza->after);
    }
}
