<?php

namespace Database\Factories\Fiscal;

use App\Enums\CanalFiscal;
use App\Enums\FiscalNoteEstado;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Tenant\Venue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FiscalNote>
 */
class FiscalNoteFactory extends Factory
{
    protected $model = FiscalNote::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'attendance_id' => Attendance::factory()->closed(),
            'tentativa' => 1,
            'tipo' => 'nfce',
            'estado' => FiscalNoteEstado::Aguardando,
            'origem' => 'manual',
            'canal' => CanalFiscal::Salao,
            'solicitada_por' => null,
            'chave_idempotencia' => fake()->uuid().':'.fake()->uuid().':1',
            'valor_total' => '10.00',
            'tentativas_envio' => 0,
        ];
    }

    public function aguardando(): static
    {
        return $this->state(fn (): array => [
            'estado' => FiscalNoteEstado::Aguardando,
            'motivo_codigo' => null,
            'motivo_detalhe' => null,
        ]);
    }

    public function pendente(): static
    {
        return $this->state(fn (): array => [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => fake()->uuid(),
            'ambiente' => 'homologacao',
            'status_provedor' => 'pendente',
            'motivo_codigo' => null,
            'motivo_detalhe' => null,
        ]);
    }

    public function bloqueada(string $motivo): static
    {
        return $this->state(fn (): array => [
            'estado' => FiscalNoteEstado::Bloqueada,
            'motivo_codigo' => $motivo,
        ]);
    }

    public function falhou(): static
    {
        return $this->state(fn (): array => [
            'estado' => FiscalNoteEstado::Falhou,
            'motivo_codigo' => 'emissao_esgotada',
        ]);
    }

    public function bloqueadaProvedor(string $motivo = 'emissao_bloqueada_por_inadimplencia'): static
    {
        return $this->state(fn (): array => [
            'estado' => FiscalNoteEstado::BloqueadaProvedor,
            'motivo_codigo' => $motivo,
        ]);
    }

    public function recusada(string $motivo = 'validacao_falhou'): static
    {
        return $this->state(fn (): array => [
            'estado' => FiscalNoteEstado::Recusada,
            'motivo_codigo' => $motivo,
        ]);
    }
}
