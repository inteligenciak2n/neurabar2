<?php

namespace Database\Factories;

use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\NotaFlowsWebhookEstado;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<NotaFlowsOrganizacao>
 */
class NotaFlowsOrganizacaoFactory extends Factory
{
    protected $model = NotaFlowsOrganizacao::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'estado' => NotaFlowsVinculoEstado::Pendente,
            'escopos' => config('notaflows.escopos_vinculo', [
                'organizacoes:provisionar',
                'notas:emitir',
                'notas:consultar',
                'certificados:gerir',
                'organizacoes:gerir',
                'webhooks:gerir',
            ]),
            'tentativa_credencial' => 1,
        ];
    }

    public function pendente(): static
    {
        return $this->state(fn (): array => [
            'estado' => NotaFlowsVinculoEstado::Pendente,
        ]);
    }

    public function organizacaoCriada(): static
    {
        return $this->state(fn (): array => [
            'estado' => NotaFlowsVinculoEstado::OrganizacaoCriada,
            'organizacao_uuid' => (string) Str::uuid(),
            'estado_remoto' => 'ativa',
            'provisionado_em' => now(),
        ]);
    }

    public function ativo(): static
    {
        return $this->state(fn (): array => [
            'estado' => NotaFlowsVinculoEstado::Ativo,
            'organizacao_uuid' => (string) Str::uuid(),
            'estado_remoto' => 'ativa',
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => Str::random(40),
            'provisionado_em' => now(),
        ]);
    }

    public function comWebhookAtivo(string $segredo): static
    {
        return $this->state(fn (): array => [
            'webhook_referencia' => (string) Str::uuid(),
            'webhook_segredo' => $segredo,
            'webhook_estado' => NotaFlowsWebhookEstado::Ativo,
            'webhook_tentativa' => 1,
            'webhook_registrado_em' => now(),
        ]);
    }

    public function suspenso(): static
    {
        return $this->state(fn (): array => [
            'estado' => NotaFlowsVinculoEstado::Suspenso,
            'organizacao_uuid' => (string) Str::uuid(),
            'estado_remoto' => 'suspensa',
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => Str::random(40),
            'provisionado_em' => now(),
        ]);
    }

    public function encerrado(): static
    {
        return $this->state(fn (): array => [
            'estado' => NotaFlowsVinculoEstado::Encerrado,
            'organizacao_uuid' => (string) Str::uuid(),
            'estado_remoto' => 'encerrada',
            'encerrado_em' => now(),
        ]);
    }
}
