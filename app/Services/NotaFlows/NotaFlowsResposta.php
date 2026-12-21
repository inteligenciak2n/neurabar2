<?php

namespace App\Services\NotaFlows;

/**
 * Resposta 2xx da API NotaFlows já normalizada (JSON decodificado e cabeçalhos).
 */
final readonly class NotaFlowsResposta
{
    /**
     * @var array<string, string>
     */
    private array $cabecalhos;

    /**
     * @param  array<string, mixed>  $json
     * @param  array<string, string|array<int, string>>  $cabecalhos
     */
    public function __construct(
        private int $status,
        private array $json = [],
        array $cabecalhos = [],
    ) {
        $this->cabecalhos = self::normalizarCabecalhos($cabecalhos);
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, mixed>
     */
    public function json(): array
    {
        return $this->json;
    }

    public function cabecalho(string $nome): ?string
    {
        return $this->cabecalhos[strtolower($nome)] ?? null;
    }

    /**
     * @return array<string, string> cabeçalhos normalizados com nomes em minúsculas
     */
    public function cabecalhos(): array
    {
        return $this->cabecalhos;
    }

    public function ehReplayIdempotente(): bool
    {
        return strtolower(trim((string) $this->cabecalho('Idempotent-Replay'))) === 'true';
    }

    /**
     * @param  array<string, string|array<int, string>>  $cabecalhos
     * @return array<string, string>
     */
    private static function normalizarCabecalhos(array $cabecalhos): array
    {
        $normalizados = [];

        foreach ($cabecalhos as $nome => $valor) {
            if (is_array($valor)) {
                $valor = implode(', ', array_map(static fn ($item): string => (string) $item, $valor));
            }

            $normalizados[strtolower((string) $nome)] = (string) $valor;
        }

        return $normalizados;
    }
}
