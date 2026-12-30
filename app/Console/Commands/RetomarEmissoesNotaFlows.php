<?php

namespace App\Console\Commands;

use App\Enums\FiscalNoteEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Varredura agendada que reenfileira notas presas com a mesma chave (T5.6, D12).
 */
class RetomarEmissoesNotaFlows extends Command
{
    protected $signature = 'notaflows:retomar-emissoes';

    protected $description = 'Reenfileira emissões NFC-e presas (aguardando >5min, enviando >10min).';

    public function handle(): int
    {
        $agora = now();
        $total = 0;

        $vinculos = NotaFlowsOrganizacao::query()
            ->where('estado', NotaFlowsVinculoEstado::Ativo->value)
            ->get();

        foreach ($vinculos as $vinculo) {
            try {
                $venue = Venue::query()->find($vinculo->venue_id);

                if ($venue === null) {
                    throw new RuntimeException('Venue do vínculo NotaFlows não encontrado.');
                }

                $reenfileiradas = app(ExecutarNoContextoDoVenue::class)->executar(
                    $venue,
                    function () use ($agora): int {
                        $notas = FiscalNote::query()
                            ->where(function ($query) use ($agora): void {
                                $query->where(function ($aguardando) use ($agora): void {
                                    $aguardando->where('estado', FiscalNoteEstado::Aguardando->value)
                                        ->where('updated_at', '<', $agora->copy()->subMinutes(5));
                                })->orWhere(function ($enviando) use ($agora): void {
                                    $enviando->where('estado', FiscalNoteEstado::Enviando->value)
                                        ->where('updated_at', '<', $agora->copy()->subMinutes(10));
                                });
                            })
                            ->get();

                        foreach ($notas as $nota) {
                            EmitirNfceJob::dispatch((string) $nota->venue_id, (string) $nota->id);
                        }

                        return $notas->count();
                    },
                );

                $total += (int) $reenfileiradas;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->line($total.' notas reenfileiradas');

        return self::SUCCESS;
    }
}
