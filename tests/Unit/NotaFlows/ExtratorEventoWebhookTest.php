<?php

namespace Tests\Unit\NotaFlows;

use App\Support\NotaFlows\ExtratorEventoWebhook;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Extrator tolerante do envelope P1 (T6.4, D5).
 *
 * Referência do plano: ExtratorEventoWebhookTest.
 */
class ExtratorEventoWebhookTest extends TestCase
{
    public function test_formas_do_corpo(): void
    {
        $uuid = (string) Str::uuid();

        $this->assertSame([
            'evento' => 'nota.autorizada',
            'referencia' => $uuid,
            'valido_ate' => null,
        ], ExtratorEventoWebhook::extrair([
            'evento' => 'nota.autorizada',
            'referencia' => $uuid,
        ]));

        $this->assertSame([
            'evento' => 'nota.rejeitada',
            'referencia' => $uuid,
            'valido_ate' => null,
        ], ExtratorEventoWebhook::extrair([
            'tipo' => 'nota.rejeitada',
            'dados' => ['referencia' => $uuid],
        ]));

        $this->assertSame([
            'evento' => 'certificado_vencendo',
            'referencia' => null,
            'valido_ate' => '2027-01-31',
        ], ExtratorEventoWebhook::extrair([
            'event' => 'certificado_vencendo',
            'dados' => ['valido_ate' => '2027-01-31'],
        ]));

        $this->assertSame([
            'evento' => 'nota.cancelada',
            'referencia' => null,
            'valido_ate' => null,
        ], ExtratorEventoWebhook::extrair([
            'evento' => 'nota.cancelada',
            'referencia' => 'nao-e-uuid',
        ]));

        $this->assertSame([
            'evento' => null,
            'referencia' => $uuid,
            'valido_ate' => null,
        ], ExtratorEventoWebhook::extrair([
            'evento' => 'Nota Invalida!',
            'referencia' => $uuid,
        ]));

        $this->assertSame([
            'evento' => 'certificado.vencendo',
            'referencia' => null,
            'valido_ate' => null,
        ], ExtratorEventoWebhook::extrair([
            'evento' => 'certificado.vencendo',
            'dados' => ['valido_ate' => '2027-02-30'],
        ]));

        $this->assertSame([
            'evento' => 'nota.autorizada',
            'referencia' => $uuid,
            'valido_ate' => null,
        ], ExtratorEventoWebhook::extrair([
            'event' => 'nota.cancelada',
            'tipo' => 'nota.rejeitada',
            'evento' => 'nota.autorizada',
            'referencia' => $uuid,
        ]));
    }
}
