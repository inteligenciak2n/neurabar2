<?php

namespace Tests\Feature\NotaFlows;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Agendamentos da fase-6 (T6.3, T6.6, T6.7).
 *
 * Referência do plano: AgendamentoNotaFlowsFase6Test.
 */
class AgendamentoNotaFlowsFase6Test extends TestCase
{
    public function test_agendamentos_registrados(): void
    {
        Artisan::call('schedule:list');

        $eventos = collect($this->app->make(Schedule::class)->events());

        $verificar = $eventos->first(
            static fn ($e): bool => str_contains((string) $e->command, 'notaflows:webhooks:verificar'),
        );
        $this->assertNotNull($verificar, 'Agendamento de notaflows:webhooks:verificar ausente.');
        $this->assertSame('30 6 * * *', $verificar->expression);
        $this->assertTrue($verificar->onOneServer);
        $this->assertTrue($verificar->withoutOverlapping);

        $varrer = $eventos->first(
            static fn ($e): bool => str_contains((string) $e->command, 'notaflows:webhooks:varrer'),
        );
        $this->assertNotNull($varrer, 'Agendamento de notaflows:webhooks:varrer ausente.');
        $this->assertSame('*/2 * * * *', $varrer->expression);
        $this->assertTrue($varrer->onOneServer);
        $this->assertTrue($varrer->withoutOverlapping);

        $sincronizar = $eventos->first(
            static fn ($e): bool => str_contains((string) $e->command, 'notaflows:notas:sincronizar'),
        );
        $this->assertNotNull($sincronizar, 'Agendamento de notaflows:notas:sincronizar ausente.');
        $this->assertSame('* * * * *', $sincronizar->expression);
        $this->assertTrue($sincronizar->onOneServer);
        $this->assertTrue($sincronizar->withoutOverlapping);
    }
}
