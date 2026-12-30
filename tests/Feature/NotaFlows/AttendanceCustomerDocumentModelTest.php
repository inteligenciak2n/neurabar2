<?php

namespace Tests\Feature\NotaFlows;

use App\Models\Orders\Attendance;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Atributo `customer_document` no model Attendance (T11.1, D1, D2).
 *
 * Referência do plano: AttendanceCustomerDocumentModelTest.
 */
class AttendanceCustomerDocumentModelTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_atributo_oculto_em_serializacao(): void
    {
        $atendimento = Attendance::factory()
            ->comDocumentoConsumidor('52998224725')
            ->create();

        $this->assertSame('52998224725', $atendimento->customer_document);
        $this->assertArrayNotHasKey('customer_document', $atendimento->toArray());
        $this->assertStringNotContainsString('52998224725', $atendimento->toJson());
        $this->assertStringNotContainsString('customer_document', $atendimento->toJson());
    }

    public function test_mutator_normaliza_mascara_e_vazio_para_null(): void
    {
        $atendimento = new Attendance;
        $atendimento->customer_document = '529.982.247-25';
        $this->assertSame('52998224725', $atendimento->customer_document);

        $atendimento->customer_document = '  ';
        $this->assertNull($atendimento->customer_document);

        $atendimento->customer_document = null;
        $this->assertNull($atendimento->customer_document);
    }
}
