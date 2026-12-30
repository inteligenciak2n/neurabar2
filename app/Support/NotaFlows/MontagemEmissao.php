<?php

namespace App\Support\NotaFlows;

use App\Enums\CanalFiscal;

/**
 * Resultado puro do mapper comanda -> EmissaoRequest (T5.3).
 */
final readonly class MontagemEmissao
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, array<string, mixed>>  $snapshots
     */
    public function __construct(
        public array $payload,
        public array $snapshots,
        public string $valorTotal,
        public CanalFiscal $canal,
    ) {}
}
