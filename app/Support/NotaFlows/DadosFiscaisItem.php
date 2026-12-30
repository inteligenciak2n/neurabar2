<?php

namespace App\Support\NotaFlows;

use App\Enums\PerfilTributario;

/**
 * Dados fiscais efetivos de um produto/combo após a resolução item → padrão do venue (T4.3).
 */
final readonly class DadosFiscaisItem
{
    /**
     * @param  array<string, 'item'|'padrao_venue'>  $fontes
     */
    public function __construct(
        public string $ncm,
        public string $cfop,
        public string $unidade,
        public int $origem,
        public ?string $csosn,
        public PerfilTributario $perfilTributario,
        public ?string $gtin,
        public array $fontes,
    ) {}
}
