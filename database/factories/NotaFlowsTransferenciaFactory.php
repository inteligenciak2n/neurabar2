<?php

namespace Database\Factories;

use App\Enums\NotaFlowsTransferenciaEstado;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<NotaFlowsTransferencia>
 */
class NotaFlowsTransferenciaFactory extends Factory
{
    protected $model = NotaFlowsTransferencia::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'venue_aberta_id' => fn (array $attributes) => $attributes['venue_id'],
            'documento' => '11222333000181',
            'tentativa' => 1,
            'chave_idempotencia' => fn (array $attributes): string => sprintf(
                'neurabar:transf:%s:%s:%d',
                (string) $attributes['venue_id'],
                (string) $attributes['documento'],
                (int) $attributes['tentativa'],
            ),
            'transferencia_uuid' => (string) Str::uuid(),
            'estado' => NotaFlowsTransferenciaEstado::Pendente,
            'escopos' => config('notaflows.escopos_vinculo', [
                'organizacoes:provisionar',
                'notas:emitir',
                'notas:consultar',
                'certificados:gerir',
                'organizacoes:gerir',
                'webhooks:gerir',
            ]),
            'falhas_consecutivas' => 0,
            'proxima_consulta_em' => null,
        ];
    }

    public function solicitada(): static
    {
        return $this->state(fn (): array => [
            'estado' => NotaFlowsTransferenciaEstado::Solicitada,
            'solicitada_em' => now(),
        ]);
    }

    public function concluida(): static
    {
        return $this->state(fn (): array => [
            'estado' => NotaFlowsTransferenciaEstado::Concluida,
            'solicitada_em' => now()->subHour(),
            'encerrada_em' => now(),
        ]);
    }

    public function recusada(): static
    {
        return $this->state(fn (): array => [
            'estado' => NotaFlowsTransferenciaEstado::Recusada,
            'motivo_recusa' => 'contrato_em_vigor',
            'venue_aberta_id' => null,
            'solicitada_em' => now()->subHours(2),
            'encerrada_em' => now(),
        ]);
    }

    public function aguardandoConversaoManual(): static
    {
        return $this->state(fn (): array => [
            'estado' => NotaFlowsTransferenciaEstado::AguardandoConversaoManual,
            'ultimo_erro_codigo' => 'organizacao_em_varejo',
            'transferencia_uuid' => null,
        ]);
    }
}
